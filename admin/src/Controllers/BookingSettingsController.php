<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\ModuleSetting;
use App\Models\SettingsAudit;
use App\Models\User;
use App\Services\MailDeliveryException;
use App\Services\Mailer;
use App\Services\RateLimiter;
use App\Services\SettingsCrypto;
use App\Services\SettingsKeyException;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use RuntimeException;

class BookingSettingsController
{
    public const BOUNDS = [
        ModuleSetting::KEY_HOLD_HOURS => [1, 168],
        ModuleSetting::KEY_OTP_EXPIRY_MINUTES => [1, 60],
        ModuleSetting::KEY_OTP_MAX_ATTEMPTS => [1, 20],
        ModuleSetting::KEY_ID_PROOF_RETENTION_DAYS => [1, 365],
        ModuleSetting::KEY_CANCELLED_EXPIRED_ID_RETENTION_DAYS => [1, 365],
        ModuleSetting::KEY_PAYMENT_PROOF_RETENTION_DAYS => [1, 365],
        ModuleSetting::KEY_GUEST_MIN_LEAD_DAYS => [1, 30],
        ModuleSetting::KEY_BALANCE_DUE_HOURS => [1, 336],
        ModuleSetting::KEY_SMTP_PORT => [1, 65535],
    ];

    public const ALLOWED_ENCRYPTIONS = ['tls', 'ssl', 'none'];

    private const BOOLEAN_KEYS = [
        ModuleSetting::KEY_MODULE_ENABLED,
        ModuleSetting::KEY_OFFLINE_PAYMENT_ENABLED,
        ModuleSetting::KEY_DEV_MODE,
        ModuleSetting::KEY_SMTP_DEBUG_ERRORS,
        ModuleSetting::KEY_DEV_MODE_SEND_EMAIL,
        ModuleSetting::KEY_SHOW_UNAVAILABLE_DATES,
    ];

    private const BANK_AND_UPI_KEYS = [
        ModuleSetting::KEY_BANK_ACCOUNT_NAME,
        ModuleSetting::KEY_BANK_NAME,
        ModuleSetting::KEY_BANK_ACCOUNT_NUMBER,
        ModuleSetting::KEY_BANK_IFSC,
        ModuleSetting::KEY_UPI_ID,
    ];

    private SettingsCrypto $crypto;
    private Mailer $mailer;
    private ConnectionInterface $db;
    private RateLimiter $rateLimiter;

    public function __construct(
        SettingsCrypto $crypto,
        Mailer $mailer,
        ?ConnectionInterface $db = null,
        ?RateLimiter $rateLimiter = null
    ) {
        $this->crypto = $crypto;
        $this->mailer = $mailer;
        $this->db = $db ?? Capsule::connection();
        $this->rateLimiter = $rateLimiter ?? new RateLimiter($this->db);
    }

    public function index(Request $request, Response $response): Response
    {
        try {
            return $this->loadSettings($response);
        } catch (SettingsKeyException $e) {
            return $this->encryptionKeyError($response, $e);
        }
    }

    private function loadSettings(Response $response): Response
    {
        $rows = ModuleSetting::all()->keyBy('key');
        $settings = [];

        foreach (ModuleSetting::DEFAULTS as $key => $defaultValue) {
            $row = $rows->get($key);
            $isSecret = in_array($key, ModuleSetting::SECRET_KEYS, true);
            $rawValue = $row !== null ? (string) ($row->value ?? '') : (string) $defaultValue;

            if ($isSecret) {
                $settings[$key] = [
                    'key' => $key,
                    'value' => '',
                    'is_secret' => true,
                    'is_set' => $rawValue !== '',
                    'updated_at' => $row?->updated_at?->format('Y-m-d H:i:s'),
                ];
            } else {
                $settings[$key] = [
                    'key' => $key,
                    'value' => $rawValue,
                    'is_secret' => false,
                    'is_set' => $rawValue !== '',
                    'updated_at' => $row?->updated_at?->format('Y-m-d H:i:s'),
                ];
            }
        }

        $audit = SettingsAudit::with('actor')
            ->orderBy('changed_at', 'desc')
            ->orderBy('id', 'desc')
            ->limit(25)
            ->get()
            ->map(fn (SettingsAudit $entry) => [
                'id' => $entry->id,
                'key' => $entry->key,
                'action' => $entry->action,
                'actor' => $entry->actor?->full_name ?? $entry->actor?->username ?? 'System',
                'changed_at' => $entry->changed_at?->format('Y-m-d H:i:s'),
            ])
            ->toArray();

        return $this->json($response, [
            'settings' => $settings,
            'audit' => $audit,
            'bounds' => self::BOUNDS,
            'encryptions' => self::ALLOWED_ENCRYPTIONS,
        ]);
    }

    public function update(Request $request, Response $response): Response
    {
        try {
            return $this->saveSettings($request, $response);
        } catch (SettingsKeyException $e) {
            return $this->encryptionKeyError($response, $e);
        }
    }

    private function encryptionKeyError(Response $response, SettingsKeyException $e): Response
    {
        return $this->json($response, [
            'error' => 'Settings could not be encrypted or decrypted on the server. Check that APP_SETTINGS_KEY '
                . 'is set correctly in admin/.env and that PHP\'s sodium extension is enabled. ('
                . $e->getMessage() . ')',
        ], 500);
    }

    private function saveSettings(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $input = is_array($body['settings'] ?? null) ? $body['settings'] : $body;
        $userId = $request->getAttribute('user_id');

        $clearFlags = $this->parseClearFlags($body, $input);
        $existingRows = ModuleSetting::all()->keyBy('key');

        $errors = [];
        $pendingChanges = [];
        $effectiveValues = [];

        foreach (ModuleSetting::DEFAULTS as $key => $defaultValue) {
            $existingRow = $existingRows->get($key);
            $existingRaw = $existingRow !== null ? (string) ($existingRow->value ?? '') : (string) $defaultValue;

            if (in_array($key, ModuleSetting::SECRET_KEYS, true)) {
                $wantsClear = !empty($clearFlags[$key]);
                $submitted = array_key_exists($key, $input) ? trim((string) $input[$key]) : '';

                if ($wantsClear) {
                    $effectiveValues[$key] = '';
                    if ($existingRaw !== '') {
                        $pendingChanges[$key] = [
                            'value' => '',
                            'is_secret' => true,
                            'action' => SettingsAudit::ACTION_CLEARED,
                        ];
                    }
                } elseif ($submitted !== '') {
                    if (strlen($submitted) > 255) {
                        $errors[$key] = "{$key} must be 255 characters or less.";
                        continue;
                    }
                    $effectiveValues[$key] = $submitted;
                    $pendingChanges[$key] = [
                        'value' => $this->crypto->encrypt($submitted),
                        'is_secret' => true,
                        'action' => SettingsAudit::ACTION_SET,
                    ];
                } else {
                    // Blank secret submission preserves existing stored secret.
                    $effectiveValues[$key] = $existingRaw !== '' ? '[set]' : '';
                }
                continue;
            }

            if (!array_key_exists($key, $input)) {
                $effectiveValues[$key] = $existingRaw;
                continue;
            }

            $validated = $this->validateSettingValue($key, $input[$key]);
            if (isset($validated['error'])) {
                $errors[$key] = $validated['error'];
                continue;
            }

            $normalized = $validated['value'];
            $effectiveValues[$key] = $normalized;

            if ($normalized !== $existingRaw) {
                $pendingChanges[$key] = [
                    'value' => $normalized,
                    'is_secret' => false,
                    'action' => $normalized === ''
                        ? SettingsAudit::ACTION_CLEARED
                        : SettingsAudit::ACTION_SET,
                ];
            }
        }

        // Dev emails only make sense with Dev Mode on. Turning Dev Mode off clears them.
        $devModeOn = ($effectiveValues[ModuleSetting::KEY_DEV_MODE] ?? 'false') === 'true';
        $sendEmailOn = ($effectiveValues[ModuleSetting::KEY_DEV_MODE_SEND_EMAIL] ?? 'false') === 'true';
        if (!$devModeOn && $sendEmailOn) {
            $requestedEmail = $input[ModuleSetting::KEY_DEV_MODE_SEND_EMAIL] ?? null;
            if ($requestedEmail !== null && $this->parseBool($requestedEmail) === true) {
                $errors[ModuleSetting::KEY_DEV_MODE_SEND_EMAIL] = 'Turn on Dev Mode before enabling dev emails.';
            } else {
                $effectiveValues[ModuleSetting::KEY_DEV_MODE_SEND_EMAIL] = 'false';
                $pendingChanges[ModuleSetting::KEY_DEV_MODE_SEND_EMAIL] = [
                    'value' => 'false',
                    'is_secret' => false,
                    'action' => SettingsAudit::ACTION_SET,
                ];
            }
        }

        $offlineEnabled = ($effectiveValues[ModuleSetting::KEY_OFFLINE_PAYMENT_ENABLED] ?? 'false') === 'true';
        if ($offlineEnabled) {
            $missingBankFields = [];
            foreach (self::BANK_AND_UPI_KEYS as $bankKey) {
                if (trim((string) ($effectiveValues[$bankKey] ?? '')) === '') {
                    $missingBankFields[] = $bankKey;
                }
            }
            if (!empty($missingBankFields)) {
                $errors[ModuleSetting::KEY_OFFLINE_PAYMENT_ENABLED] =
                    'Bank and UPI fields are required before offline payment can be enabled: '
                    . implode(', ', $missingBankFields) . '.';
            }
        }

        if (!empty($errors)) {
            return $this->json($response, [
                'error' => 'Validation failed',
                'errors' => $errors,
            ], 422);
        }

        $now = Carbon::now();
        $this->db->transaction(function () use ($pendingChanges, $userId, $now): void {
            foreach ($pendingChanges as $key => $change) {
                ModuleSetting::updateOrCreate(
                    ['key' => $key],
                    [
                        'value' => $change['value'],
                        'is_secret' => $change['is_secret'],
                        'updated_by' => $userId,
                        'updated_at' => $now,
                    ]
                );

                SettingsAudit::create([
                    'key' => $key,
                    'actor_user_id' => $userId,
                    'changed_at' => $now,
                    'action' => $change['action'],
                ]);
            }
        });

        return $this->json($response, [
            'success' => true,
            'message' => empty($pendingChanges)
                ? 'No settings changed.'
                : sprintf('%d setting(s) updated successfully.', count($pendingChanges)),
            'changed_keys' => array_keys($pendingChanges),
        ]);
    }

    public function sendTestEmail(Request $request, Response $response): Response
    {
        $data = (array) ($request->getParsedBody() ?? []);
        $recipient = trim((string) ($data['recipient'] ?? ''));
        $userId = $request->getAttribute('user_id');

        if ($recipient === '') {
            $user = $userId ? User::find($userId) : null;
            $recipient = trim((string) ($user?->email ?? ''));
        }

        if ($recipient === '' || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return $this->json($response, ['error' => 'A valid recipient email address is required.'], 400);
        }

        $rateKey = RateLimiter::key('test_email_user', (string) ($userId ?? $recipient));
        $limit = $this->rateLimiter->attempt(
            $rateKey,
            RateLimiter::TEST_EMAIL_USER_MAX,
            RateLimiter::TEST_EMAIL_USER_WINDOW
        );
        if (!$limit['allowed']) {
            return $this->json(
                $response,
                ['error' => 'Too many test emails sent recently. Please try again later.'],
                429
            )->withHeader('Retry-After', (string) $limit['retry_after']);
        }

        try {
            $this->mailer->sendTestEmail($recipient);

            return $this->json($response, [
                'success' => true,
                'message' => 'Test email sent successfully.',
            ]);
        } catch (RuntimeException $e) {
            $body = ['error' => $e->getMessage()];
            if (ModuleSetting::getBool(ModuleSetting::KEY_SMTP_DEBUG_ERRORS, false)) {
                // Super-admin only, returned to this response only. Never logged.
                $body['details'] = $e instanceof MailDeliveryException
                    ? $e->details
                    : ['exception' => get_class($e)];
            }

            return $this->json($response, $body, 400);
        }
    }

    /**
     * @return array{value?: string, error?: string}
     */
    private function validateSettingValue(string $key, $rawValue): array
    {
        if (in_array($key, self::BOOLEAN_KEYS, true)) {
            $parsed = $this->parseBool($rawValue);
            if ($parsed === null) {
                return ['error' => "{$key} must be true or false."];
            }

            return ['value' => $parsed ? 'true' : 'false'];
        }

        if (isset(self::BOUNDS[$key])) {
            [$min, $max] = self::BOUNDS[$key];
            $intVal = $this->parseInt($rawValue);
            if ($intVal === null || $intVal < $min || $intVal > $max) {
                return ['error' => "{$key} must be an integer between {$min} and {$max}."];
            }

            return ['value' => (string) $intVal];
        }

        $strVal = trim((string) ($rawValue ?? ''));

        if ($key === ModuleSetting::KEY_SMTP_ENCRYPTION) {
            $lower = strtolower($strVal);
            if (!in_array($lower, self::ALLOWED_ENCRYPTIONS, true)) {
                return ['error' => 'smtp_encryption must be one of: tls, ssl, none.'];
            }

            return ['value' => $lower];
        }

        if ($key === ModuleSetting::KEY_DEV_MODE_BANNER_TEXT) {
            if ($strVal === '') {
                return ['error' => 'Dev Mode banner text is required.'];
            }
            if (mb_strlen($strVal) > ModuleSetting::DEV_MODE_BANNER_TEXT_MAX_LENGTH) {
                $max = ModuleSetting::DEV_MODE_BANNER_TEXT_MAX_LENGTH;
                return ['error' => "Dev Mode banner text must be {$max} characters or less."];
            }
            if (preg_match('/[<>]/', $strVal)) {
                return ['error' => 'Dev Mode banner text must be plain text (no < or > characters).'];
            }

            return ['value' => $strVal];
        }

        if ($key === ModuleSetting::KEY_MAIL_FROM_ADDRESS) {
            if ($strVal !== '' && !filter_var($strVal, FILTER_VALIDATE_EMAIL)) {
                return ['error' => 'mail_from_address must be a valid email address.'];
            }
        }

        if ($key === ModuleSetting::KEY_BANK_IFSC && $strVal !== '') {
            $strVal = strtoupper($strVal);
        }

        if (strlen($strVal) > 255) {
            return ['error' => "{$key} must be 255 characters or less."];
        }

        return ['value' => $strVal];
    }

    /**
     * @return array<string, bool>
     */
    private function parseClearFlags(array $body, array $input): array
    {
        $flags = [];
        $list = $body['clear_secrets'] ?? $input['clear_secrets'] ?? [];
        if (is_array($list)) {
            foreach ($list as $key) {
                if (in_array($key, ModuleSetting::SECRET_KEYS, true)) {
                    $flags[$key] = true;
                }
            }
        }

        foreach (ModuleSetting::SECRET_KEYS as $secretKey) {
            $clearParam = 'clear_' . $secretKey;
            $raw = $body[$clearParam] ?? $input[$clearParam] ?? false;
            if ($this->parseBool($raw) === true) {
                $flags[$secretKey] = true;
            }
        }

        return $flags;
    }

    private function parseBool($value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            if ($value === 1) {
                return true;
            }
            if ($value === 0) {
                return false;
            }

            return null;
        }

        if (is_string($value)) {
            $lower = strtolower(trim($value));
            if (in_array($lower, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($lower, ['0', 'false', 'no', 'off'], true)) {
                return false;
            }
        }

        return null;
    }

    private function parseInt($value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }

        if (is_float($value) && (float) (int) $value === $value) {
            return (int) $value;
        }

        return null;
    }

    private function json(Response $response, array $payload, int $status = 200): Response
    {
        $response->getBody()->write((string) json_encode($payload));

        return $response->withStatus($status)->withHeader('Content-Type', 'application/json');
    }
}
