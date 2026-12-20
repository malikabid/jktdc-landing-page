<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Property;
use App\Models\PropertyPaymentAccount;
use App\Services\PrivateStorage;
use App\Services\SettingsCrypto;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Admin API for a property's own bank and UPI details (Blackout-style section).
 * Account numbers are encrypted at rest and never returned in full.
 */
final class PropertyPaymentAccountController
{
    public const MAX_QR_BYTES = 2097152; // 2 MB

    private const QR_EXTENSIONS = ['png', 'jpg', 'jpeg'];

    private const QR_MIMES = [
        'png' => ['image/png'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
    ];

    public function __construct(
        private string $basePath,
        private SettingsCrypto $crypto,
        private PrivateStorage $uploadHelper
    ) {
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        $property = Property::find($args['id']);
        if (!$property) {
            return $this->json($response, ['error' => 'Property not found'], 404);
        }

        $account = PropertyPaymentAccount::where('property_id', $property->id)->first();

        return $this->json($response, ['payment_account' => $this->format($account)]);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $property = Property::find($args['id']);
        if (!$property) {
            return $this->json($response, ['error' => 'Property not found'], 404);
        }

        $data = (array) ($request->getParsedBody() ?? []);
        $existing = PropertyPaymentAccount::where('property_id', $property->id)->first();

        $attrs = [];
        $useGlobal = array_key_exists('use_global', $data)
            ? filter_var($data['use_global'], FILTER_VALIDATE_BOOLEAN)
            : ($existing?->use_global ?? true);
        $attrs['use_global'] = $useGlobal;

        foreach (['account_name', 'bank_branch'] as $field) {
            if (array_key_exists($field, $data)) {
                $attrs[$field] = $this->nullIfEmpty($data[$field]);
            }
        }

        if (array_key_exists('ifsc', $data)) {
            $ifsc = strtoupper(trim((string) $data['ifsc']));
            if ($ifsc !== '' && preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $ifsc) !== 1) {
                return $this->json($response, ['error' => 'IFSC code must look like ABCD0123456.'], 400);
            }
            $attrs['ifsc'] = $this->nullIfEmpty($ifsc);
        }

        if (array_key_exists('upi_id', $data)) {
            $upi = trim((string) $data['upi_id']);
            if ($upi !== '' && preg_match('/^[A-Za-z0-9._-]{2,}@[A-Za-z]{2,}$/', $upi) !== 1) {
                return $this->json($response, ['error' => 'UPI ID must look like name@bank.'], 400);
            }
            $attrs['upi_id'] = $this->nullIfEmpty($upi);
        }

        if (array_key_exists('upi_number', $data)) {
            $upiNumber = trim((string) $data['upi_number']);
            if ($upiNumber !== '' && preg_match('/^[0-9]{10}$/', $upiNumber) !== 1) {
                return $this->json($response, ['error' => 'UPI number must be 10 digits.'], 400);
            }
            $attrs['upi_number'] = $this->nullIfEmpty($upiNumber);
        }

        // A value of only asterisks is the mask shown for a saved number: keep the stored number.
        $keepStoredNumber = preg_match('/^\*+$/', trim((string) ($data['account_number'] ?? ''))) === 1;

        if (array_key_exists('account_number', $data) && !$keepStoredNumber) {
            $number = preg_replace('/\s+/', '', (string) $data['account_number']) ?? '';
            if ($number === '') {
                // Blank account number means "use the global account".
                $attrs['account_number_enc'] = null;
            } elseif (preg_match('/^[0-9]{6,20}$/', $number) !== 1) {
                return $this->json($response, ['error' => 'Account number must be 6 to 20 digits.'], 400);
            } else {
                try {
                    $attrs['account_number_enc'] = $this->crypto->encrypt($number);
                } catch (\Throwable $e) {
                    return $this->json($response, [
                        'error' => 'Account number could not be encrypted. Check APP_SETTINGS_KEY on the server.',
                    ], 500);
                }
            }
        }

        $current = static function (string $field) use ($attrs, $existing) {
            return array_key_exists($field, $attrs) ? $attrs[$field] : $existing?->{$field};
        };
        $hasOwnNumber = !empty($current('account_number_enc'));

        // A property's own account needs the full set of bank details.
        if (!$useGlobal && $hasOwnNumber) {
            $missing = [];
            $requiredLabels = [
                'account_name' => 'Account Name',
                'bank_branch' => 'Bank and Branch',
                'ifsc' => 'IFSC Code',
            ];
            foreach ($requiredLabels as $field => $label) {
                if (empty($current($field))) {
                    $missing[] = $label;
                }
            }
            if ($missing !== []) {
                return $this->json($response, [
                    'error' => 'Required when a property account is entered: ' . implode(', ', $missing) . '.',
                ], 400);
            }
        }

        $account = PropertyPaymentAccount::updateOrCreate(
            ['property_id' => $property->id],
            $attrs
        );

        return $this->json($response, ['success' => true, 'payment_account' => $this->format($account)]);
    }

    public function uploadQr(Request $request, Response $response, array $args): Response
    {
        $property = Property::find($args['id']);
        if (!$property) {
            return $this->json($response, ['error' => 'Property not found'], 404);
        }

        $oversizedError = $this->uploadHelper->detectOversizedPost($request);
        if ($oversizedError !== null) {
            return $this->json($response, ['error' => $oversizedError], 413);
        }

        $uploadedFile = $request->getUploadedFiles()['qr'] ?? null;
        if (!$uploadedFile instanceof UploadedFileInterface) {
            return $this->json($response, ['error' => 'No QR image uploaded. Use the "qr" field.'], 400);
        }
        if ($uploadedFile->getError() !== UPLOAD_ERR_OK) {
            $message = $this->uploadHelper->describeUploadError($uploadedFile->getError());
            return $this->json($response, ['error' => $message], 400);
        }

        $size = (int) ($uploadedFile->getSize() ?? 0);
        if ($size <= 0) {
            return $this->json($response, ['error' => 'Uploaded QR image is empty.'], 400);
        }
        if ($size > self::MAX_QR_BYTES) {
            return $this->json($response, [
                'error' => 'QR image exceeds ' . $this->uploadHelper->formatBytes(self::MAX_QR_BYTES) . '.',
            ], 413);
        }

        $extension = strtolower(pathinfo((string) ($uploadedFile->getClientFilename() ?? ''), PATHINFO_EXTENSION));
        if (!in_array($extension, self::QR_EXTENSIONS, true)) {
            return $this->json($response, ['error' => 'Only PNG and JPG images are allowed for the QR code.'], 400);
        }

        // Same folder as property images: already writable and hardened by its .htaccess.
        $uploadDir = $this->basePath . '/pub/properties/';
        if (!is_dir($uploadDir)) {
            return $this->json($response, ['error' => 'Upload folder pub/properties is missing.'], 500);
        }
        if (!is_writable($uploadDir)) {
            return $this->json($response, [
                'error' => 'Upload folder pub/properties is not writable by the web server.',
            ], 500);
        }

        $filename = sprintf(
            'payment-qr-%d-%s-%s.%s',
            $property->id,
            date('YmdHis'),
            bin2hex(random_bytes(8)),
            $extension
        );
        $targetPath = $uploadDir . $filename;
        $uploadedFile->moveTo($targetPath);

        $detectedMime = $this->uploadHelper->detectMimeType($targetPath);
        if (!in_array($detectedMime, self::QR_MIMES[$extension] ?? [], true)) {
            @unlink($targetPath);

            return $this->json($response, ['error' => 'File content does not match a valid PNG or JPG image.'], 400);
        }

        $account = PropertyPaymentAccount::where('property_id', $property->id)->first();
        if ($account?->upi_qr_path) {
            $oldPath = $this->basePath . $account->upi_qr_path;
            if (str_starts_with($account->upi_qr_path, '/pub/properties/payment-qr-') && is_file($oldPath)) {
                @unlink($oldPath);
            }
        }

        $account = PropertyPaymentAccount::updateOrCreate(
            ['property_id' => $property->id],
            ['upi_qr_path' => '/pub/properties/' . $filename]
        );

        return $this->json($response, ['success' => true, 'payment_account' => $this->format($account)]);
    }

    private function format(?PropertyPaymentAccount $account): array
    {
        $hasNumber = $account !== null && !empty($account->account_number_enc);
        $last4 = null;
        if ($hasNumber) {
            $plain = $this->crypto->decrypt($account->account_number_enc);
            $last4 = substr($plain, -4);
        }

        return [
            'use_global' => $account?->use_global ?? true,
            'account_name' => $account?->account_name,
            'bank_branch' => $account?->bank_branch,
            'ifsc' => $account?->ifsc,
            'upi_id' => $account?->upi_id,
            'upi_number' => $account?->upi_number,
            'upi_qr_url' => $account?->upi_qr_path,
            'has_account_number' => $hasNumber,
            'account_number_last4' => $last4,
        ];
    }

    private function nullIfEmpty($value): ?string
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function json(Response $response, array $payload, int $status = 200): Response
    {
        $response->getBody()->write((string) json_encode($payload, JSON_UNESCAPED_SLASHES));

        return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
    }
}
