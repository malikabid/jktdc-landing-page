<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Booking;
use App\Models\BookingEvent;
use App\Models\BookingOtp;
use App\Models\ModuleSetting;
use App\Models\Property;
use App\Models\PropertyRate;
use App\Services\AvailabilityService;
use App\Services\BookingStatusService;
use App\Services\Mailer;
use App\Services\PrivateStorage;
use App\Services\RateLimiter;
use App\Services\PaymentAccountResolver;
use App\Services\SettingsCrypto;
use Carbon\Carbon;
use DateTimeImmutable;
use DomainException;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use Monolog\Logger;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;
use Slim\Psr7\Stream;

class BookingController
{
    private AvailabilityService $availability;
    private BookingStatusService $statusService;
    private RateLimiter $rateLimiter;
    private PrivateStorage $storage;
    private SettingsCrypto $crypto;
    private Mailer $mailer;
    private Logger $logger;
    private ConnectionInterface $db;

    public function __construct(
        AvailabilityService $availability,
        BookingStatusService $statusService,
        RateLimiter $rateLimiter,
        PrivateStorage $storage,
        SettingsCrypto $crypto,
        Mailer $mailer,
        Logger $logger,
        ?ConnectionInterface $db = null
    ) {
        $this->availability = $availability;
        $this->statusService = $statusService;
        $this->rateLimiter = $rateLimiter;
        $this->storage = $storage;
        $this->crypto = $crypto;
        $this->mailer = $mailer;
        $this->logger = $logger;
        $this->db = $db ?? Capsule::connection();
    }

    public function publicConfig(Request $request, Response $response): Response
    {
        return $this->json($response, ModuleSetting::getPublicConfig());
    }

    public function publicProperties(Request $request, Response $response): Response
    {
        if (!$this->isModuleEnabled()) {
            return $this->json($response, ['error' => 'Online booking is currently unavailable.'], 503);
        }

        $params = $request->getQueryParams();
        $query = Property::with('images')->published()->orderBy('title');

        if (!empty($params['district'])) {
            $query->byDistrict((string) $params['district']);
        }

        if (!empty($params['type']) && in_array($params['type'], Property::TYPES, true)) {
            $query->byType((string) $params['type']);
        }

        $properties = $query->get();

        return $this->json($response, [
            'properties' => $properties->map(fn (Property $p) => $p->toPublicArray())->toArray(),
            'districts' => Property::DISTRICTS,
            'types' => Property::TYPES,
        ]);
    }

    public function publicProperty(Request $request, Response $response, array $args): Response
    {
        if (!$this->isModuleEnabled()) {
            return $this->json($response, ['error' => 'Online booking is currently unavailable.'], 503);
        }

        $property = Property::with('images')->published()->where('slug', $args['slug'])->first();
        if (!$property) {
            return $this->json($response, ['error' => 'Property not found.'], 404);
        }

        return $this->json($response, [
            'property' => $property->toPublicArray(),
            'payment_account' => $this->publicPaymentAccount($property),
        ]);
    }

    /**
     * Account the guest pays into, shown on the property page. Uses the property's
     * own account or the global one. Null when offline payment is off or no account is set.
     */
    private function publicPaymentAccount(Property $property): ?array
    {
        if (!ModuleSetting::getBool(ModuleSetting::KEY_OFFLINE_PAYMENT_ENABLED, true)) {
            return null;
        }

        $account = (new PaymentAccountResolver($this->crypto))->resolve($property);
        if ($account['account_number'] === '') {
            return null;
        }

        return [
            'account_name' => $account['account_name'],
            'bank_branch' => $account['bank_branch'],
            'account_number' => $account['account_number'],
            'ifsc' => $account['ifsc'],
            'upi_id' => $account['upi_id'],
            'upi_number' => $account['upi_number'],
            'upi_qr_url' => $account['upi_qr_url'],
        ];
    }

    public function publicAvailability(Request $request, Response $response, array $args): Response
    {
        if (!$this->isModuleEnabled()) {
            return $this->json($response, ['error' => 'Online booking is currently unavailable.'], 503);
        }

        $property = Property::published()->find($args['id']);
        if (!$property) {
            return $this->json($response, ['error' => 'Property not found.'], 404);
        }

        $params = $request->getQueryParams();
        $today = Carbon::today();
        $fromRaw = trim((string) ($params['from'] ?? $today->format('Y-m-d')));
        $defaultTo = $today->copy()->addDays(max(30, (int) $property->advance_booking_days))->format('Y-m-d');
        $toRaw = trim((string) ($params['to'] ?? $defaultTo));

        $fromDt = DateTimeImmutable::createFromFormat('!Y-m-d', $fromRaw);
        $toDt = DateTimeImmutable::createFromFormat('!Y-m-d', $toRaw);
        if (!$fromDt || $fromDt->format('Y-m-d') !== $fromRaw || !$toDt || $toDt->format('Y-m-d') !== $toRaw) {
            return $this->json($response, ['error' => 'from and to must be valid YYYY-MM-DD dates.'], 400);
        }

        $from = Carbon::instance($fromDt)->startOfDay();
        $to = Carbon::instance($toDt)->startOfDay();
        if ($to->lt($from) || $from->diffInDays($to) > 366) {
            return $this->json($response, ['error' => 'Invalid availability date window (max 366 days).'], 400);
        }

        return $this->json($response, [
            'property_id' => $property->id,
            'is_available' => (bool) $property->is_available,
            'unavailable_reason' => $property->is_available ? null : $property->unavailable_reason,
            'min_stay_days' => (int) $property->min_stay_days,
            'max_stay_days' => (int) $property->max_stay_days,
            'advance_booking_days' => (int) $property->advance_booking_days,
            'maintenance_days' => (int) $property->maintenance_days,
            'guest_min_lead_days' => ModuleSetting::getInt(ModuleSetting::KEY_GUEST_MIN_LEAD_DAYS, 3),
            'blocked_ranges' => $this->availability->getBlockedRanges($property, $from, $to),
        ]);
    }

    /** Fixed OTP used when Dev Mode is on. Never valid for a real booking. */
    public const DEV_MODE_OTP_CODE = '123456';

    /**
     * True only when Dev Mode is on AND the dev send-emails option is on.
     */
    public static function devModeSendsEmail(): bool
    {
        return ModuleSetting::getBool(ModuleSetting::KEY_DEV_MODE, false)
            && ModuleSetting::getBool(ModuleSetting::KEY_DEV_MODE_SEND_EMAIL, false);
    }

    /**
     * Checks a code without consuming it, so the guest can unlock "Book now" early.
     * store() still verifies and consumes the code when the booking is created.
     */
    public function verifyOtp(Request $request, Response $response): Response
    {
        if (!$this->isModuleEnabled()) {
            return $this->json($response, ['error' => 'Online booking is currently unavailable.'], 503);
        }

        $ipLimit = $this->rateLimiter->attempt(
            RateLimiter::key('otp_verify_ip', $this->getClientIp($request)),
            RateLimiter::OTP_VERIFY_IP_MAX,
            RateLimiter::OTP_VERIFY_WINDOW
        );
        if (!$ipLimit['allowed']) {
            return $this->tooManyRequests($response, $ipLimit['retry_after']);
        }

        $data = (array) ($request->getParsedBody() ?? []);
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $otpCode = trim((string) ($data['otp_code'] ?? ''));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255 || !preg_match('/^\d{6}$/', $otpCode)) {
            return $this->json($response, ['error' => 'Enter a valid email and the 6-digit code.'], 422);
        }

        $emailLimit = $this->rateLimiter->attempt(
            RateLimiter::key('otp_verify_email', $email),
            RateLimiter::OTP_VERIFY_EMAIL_MAX,
            RateLimiter::OTP_VERIFY_WINDOW
        );
        if (!$emailLimit['allowed']) {
            return $this->tooManyRequests($response, $emailLimit['retry_after']);
        }

        // One generic message for "no code" and "wrong code", so the reply does not reveal a pending code.
        // Built only where returned: json() writes into the shared body, so an early build would be appended to.
        $invalidMessage = 'The verification code is incorrect, expired, or locked. Request a new code if needed.';

        $maxAttempts = max(1, ModuleSetting::getInt(ModuleSetting::KEY_OTP_MAX_ATTEMPTS, 5));
        $otp = BookingOtp::forEmail($email)->unconsumed()->orderBy('id', 'desc')->first();

        if (!$otp || $otp->isExpired() || $otp->isLocked($maxAttempts)) {
            return $this->json($response, ['error' => $invalidMessage], 422);
        }

        if (!$otp->verifyCode($otpCode)) {
            $this->countFailedOtpAttempt($otp, $maxAttempts);

            return $this->json($response, ['error' => $invalidMessage], 422);
        }

        return $this->json($response, ['success' => true]);
    }

    /**
     * Adds one failed attempt only while the code is below the limit. The update is a single
     * conditional statement, so parallel guesses cannot skip the count.
     */
    private function countFailedOtpAttempt(BookingOtp $otp, int $maxAttempts): void
    {
        BookingOtp::where('id', $otp->id)
            ->where('attempts', '<', $maxAttempts)
            ->increment('attempts');
    }

    public function requestOtp(Request $request, Response $response): Response
    {
        if (!$this->isModuleEnabled()) {
            return $this->json($response, ['error' => 'Online booking is currently unavailable.'], 503);
        }

        $ip = $this->getClientIp($request);
        $ipLimit = $this->rateLimiter->attempt(
            RateLimiter::key('otp_ip', $ip),
            RateLimiter::OTP_IP_MAX,
            RateLimiter::OTP_IP_WINDOW
        );
        if (!$ipLimit['allowed']) {
            return $this->tooManyRequests($response, $ipLimit['retry_after']);
        }

        $data = (array) ($request->getParsedBody() ?? []);
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
            return $this->json($response, ['error' => 'A valid email address is required.'], 400);
        }

        $emailLimit = $this->rateLimiter->attempt(
            RateLimiter::key('otp_email', $email),
            RateLimiter::OTP_EMAIL_MAX,
            RateLimiter::OTP_EMAIL_WINDOW
        );
        if (!$emailLimit['allowed']) {
            return $this->tooManyRequests($response, $emailLimit['retry_after']);
        }

        $expiryMinutes = max(1, ModuleSetting::getInt(ModuleSetting::KEY_OTP_EXPIRY_MINUTES, 10));
        $devMode = ModuleSetting::getBool(ModuleSetting::KEY_DEV_MODE, false);
        // Dev Mode uses the fixed code only when dev emails are off. With dev emails on, a real code is emailed.
        $useFixedCode = $devMode && !self::devModeSendsEmail();
        $code = $useFixedCode
            ? self::DEV_MODE_OTP_CODE
            : str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $now = Carbon::now();

        BookingOtp::forEmail($email)
            ->unconsumed()
            ->update(['consumed_at' => $now]);

        BookingOtp::create([
            'email' => $email,
            'code_hash' => password_hash($code, PASSWORD_DEFAULT),
            'expires_at' => $now->copy()->addMinutes($expiryMinutes),
            'attempts' => 0,
            'consumed_at' => null,
            'ip' => $ip,
            'created_at' => $now,
        ]);

        if ($useFixedCode) {
            // Dev Mode with emails off: no email is sent; the fixed code above is the only valid OTP.
            return $this->json($response, [
                'success' => true,
                'dev_mode' => true,
                'message' => 'Dev Mode is on. No email was sent; use the fixed Dev Mode verification code.',
                'expires_in_minutes' => $expiryMinutes,
            ]);
        }

        try {
            $this->mailer->sendTemplate(
                $email,
                'Your Booking Verification Code - Kashmir Tourism',
                'emails/bookings/otp.html.twig',
                [
                    'otp_code' => $code,
                    'expiry_minutes' => $expiryMinutes,
                ]
            );
        } catch (RuntimeException $e) {
            return $this->json(
                $response,
                ['error' => 'Unable to send verification email right now. Please try again later.'],
                503
            );
        }

        return $this->json($response, [
            'success' => true,
            'message' => 'Verification code sent to your email.',
            'expires_in_minutes' => $expiryMinutes,
        ]);
    }

    public function store(Request $request, Response $response): Response
    {
        if (!$this->isModuleEnabled()) {
            return $this->json($response, ['error' => 'Online booking is currently unavailable.'], 503);
        }

        $ip = $this->getClientIp($request);
        $ipLimit = $this->rateLimiter->attempt(
            RateLimiter::key('booking_create_ip', $ip),
            RateLimiter::BOOKING_CREATE_IP_MAX,
            RateLimiter::BOOKING_CREATE_IP_WINDOW
        );
        if (!$ipLimit['allowed']) {
            return $this->tooManyRequests($response, $ipLimit['retry_after']);
        }

        $oversizedError = $this->storage->detectOversizedPost($request);
        if ($oversizedError !== null) {
            return $this->json($response, ['error' => $oversizedError], 413);
        }

        $data = (array) ($request->getParsedBody() ?? []);
        $uploadedFiles = $request->getUploadedFiles();

        $propertyId = (int) ($data['property_id'] ?? 0);
        $checkInRaw = trim((string) ($data['check_in'] ?? ''));
        $checkOutRaw = trim((string) ($data['check_out'] ?? ''));
        $guestName = trim((string) ($data['guest_name'] ?? ''));
        $phone = trim((string) ($data['phone'] ?? ''));
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $purpose = trim((string) ($data['purpose'] ?? ''));
        $guestsCount = (int) ($data['guests_count'] ?? 1);
        $otpCode = trim((string) ($data['otp_code'] ?? ''));

        if (
            $propertyId <= 0
            || $checkInRaw === ''
            || $checkOutRaw === ''
            || $guestName === ''
            || $phone === ''
            || $email === ''
            || $otpCode === ''
        ) {
            return $this->json(
                $response,
                ['error' => 'All required booking fields and OTP code must be provided.'],
                400
            );
        }

        if (strlen($guestName) > 255) {
            return $this->json($response, ['error' => 'Guest name must be 255 characters or less.'], 400);
        }

        if (!preg_match('/^[+\d\s()-]{7,30}$/', $phone)) {
            return $this->json($response, ['error' => 'Please enter a valid phone number.'], 400);
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
            return $this->json($response, ['error' => 'A valid email address is required.'], 400);
        }

        if (strlen($purpose) > 500) {
            return $this->json($response, ['error' => 'Purpose must be 500 characters or less.'], 400);
        }

        if (!preg_match('/^\d{6}$/', $otpCode)) {
            return $this->json($response, ['error' => 'Verification code must be 6 digits.'], 422);
        }

        $idProofFile = $uploadedFiles['id_proof'] ?? null;
        if (!$idProofFile instanceof UploadedFileInterface) {
            return $this->json($response, ['error' => 'ID proof upload (PDF, JPG, or PNG) is required.'], 400);
        }

        $maxAttempts = max(1, ModuleSetting::getInt(ModuleSetting::KEY_OTP_MAX_ATTEMPTS, 5));
        $otp = BookingOtp::forEmail($email)->unconsumed()->orderBy('id', 'desc')->first();

        if (!$otp || $otp->isExpired() || $otp->isLocked($maxAttempts)) {
            return $this->json(
                $response,
                ['error' => 'Verification code is invalid, expired, or locked. Please request a new code.'],
                422
            );
        }

        if (!$otp->verifyCode($otpCode)) {
            $this->countFailedOtpAttempt($otp, $maxAttempts);
            $otp->refresh();
            $message = $otp->isLocked($maxAttempts)
                ? 'Verification code locked after too many incorrect attempts. Please request a new code.'
                : 'Incorrect verification code.';

            return $this->json($response, ['error' => $message], 422);
        }

        $holdHours = max(1, ModuleSetting::getInt(ModuleSetting::KEY_HOLD_HOURS, 24));
        $storedIdProofPath = null;

        try {
            /** @var array{booking: Booking, property: Property} $created */
            $created = $this->db->transaction(function () use (
                $propertyId,
                $otp,
                $maxAttempts,
                $checkInRaw,
                $checkOutRaw,
                $guestsCount,
                $guestName,
                $phone,
                $email,
                $purpose,
                $holdHours,
                $idProofFile,
                &$storedIdProofPath
            ): array {
                $lockedProperty = Property::where('id', $propertyId)->lockForUpdate()->first();
                $validatedDates = $this->availability->assertBookable(
                    $lockedProperty,
                    $checkInRaw,
                    $checkOutRaw,
                    $guestsCount
                );

                $lockedOtp = BookingOtp::where('id', $otp->id)->lockForUpdate()->first();
                if (
                    !$lockedOtp
                    || $lockedOtp->isConsumed()
                    || $lockedOtp->isExpired()
                    || $lockedOtp->isLocked($maxAttempts)
                ) {
                    throw new DomainException(
                        'Verification code has already been used or expired. Please request a new code.',
                        422
                    );
                }

                $stored = $this->storage->storeUploadedFile($idProofFile, 'id_proof');
                $storedIdProofPath = $stored['relative_path'];

                $now = Carbon::now();
                $lockedOtp->consumed_at = $now;
                $lockedOtp->save();

                $advanceAmount = $lockedProperty->advance_amount !== null
                    ? round((float) $lockedProperty->advance_amount, 2)
                    : 0.0;
                if ($advanceAmount <= 0) {
                    throw new DomainException(
                        'Online booking is not available for this property yet. Please contact the office.',
                        422
                    );
                }

                $nights = $validatedDates['nights'];
                $pricePerDay = round((float) $lockedProperty->price_per_day, 2);
                $totalAmount = round($nights * $pricePerDay, 2);
                // The guest pays the advance now; the rest is the balance, due after confirmation.
                $chargedAdvance = min($advanceAmount, $totalAmount);
                $balanceAmount = round($totalAmount - $chargedAdvance, 2);
                $reference = $this->generateUniqueReference();

                $booking = $this->statusService->createPendingBooking([
                    'reference' => $reference,
                    'property_id' => $lockedProperty->id,
                    'check_in' => $validatedDates['check_in']->format('Y-m-d'),
                    'check_out' => $validatedDates['check_out']->format('Y-m-d'),
                    'nights' => $nights,
                    'price_per_day' => $pricePerDay,
                    'total_amount' => $totalAmount,
                    'advance_amount' => $chargedAdvance,
                    'balance_amount' => $balanceAmount,
                    'guest_name' => $guestName,
                    'phone' => $phone,
                    'email' => $email,
                    'purpose' => $purpose !== '' ? $purpose : null,
                    'guests_count' => $guestsCount,
                    'payment_method' => Booking::PAYMENT_METHOD_OFFLINE,
                    'is_test' => ModuleSetting::getBool(ModuleSetting::KEY_DEV_MODE, false),
                    'id_proof_path' => $storedIdProofPath,
                    'expires_at' => $now->copy()->addHours($holdHours),
                ]);

                return ['booking' => $booking, 'property' => $lockedProperty];
            });
        } catch (DomainException | InvalidArgumentException $e) {
            if ($storedIdProofPath !== null) {
                $this->storage->delete($storedIdProofPath);
            }
            $code = $e->getCode();
            $status = in_array($code, [400, 404, 409, 422], true) ? $code : 422;

            return $this->json($response, ['error' => $e->getMessage()], $status);
        } catch (RuntimeException $e) {
            if ($storedIdProofPath !== null) {
                $this->storage->delete($storedIdProofPath);
            }
            $code = $e->getCode();
            $status = in_array($code, [400, 413, 500], true) ? $code : 400;

            return $this->json($response, ['error' => $e->getMessage()], $status);
        }

        $booking = $created['booking'];
        $property = $created['property'];
        $booking->setRelation('property', $property);

        $paymentInstructions = $this->getPaymentInstructions($property);
        // Email clients need an absolute image URL; build it from the host this request came in on.
        $emailPaymentInstructions = $paymentInstructions;
        if ($paymentInstructions !== null && !empty($paymentInstructions['upi_qr_url'])) {
            $origin = rtrim((string) $request->getUri()->withPath('')->withQuery('')->withFragment(''), '/');
            $emailPaymentInstructions['upi_qr_url'] = $origin . $paymentInstructions['upi_qr_url'];
        }

        $emailSent = $this->sendBookingEmail(
            $booking->email,
            "Booking Request Received ({$booking->reference})",
            'emails/bookings/booking-received.html.twig',
            [
                'booking' => $this->emailBookingData($booking),
                'property' => $this->emailPropertyData($property),
                'payment_instructions' => $emailPaymentInstructions,
                'expires_at_display' => $booking->expires_at?->format('d M Y, h:i A') ?? '',
            ],
            $booking
        );

        return $this->json($response, [
            'success' => true,
            'message' => 'Booking created and dates are held pending payment.',
            'booking' => $booking->toPublicArray(),
            'payment_instructions' => $paymentInstructions,
            'email_sent' => $emailSent,
            'dev_mode' => (bool) $booking->is_test,
        ], 201);
    }

    public function uploadProof(Request $request, Response $response, array $args): Response
    {
        if (!$this->isModuleEnabled()) {
            return $this->json($response, ['error' => 'Online booking is currently unavailable.'], 503);
        }

        $ip = $this->getClientIp($request);
        $ipLimit = $this->rateLimiter->attempt(
            RateLimiter::key('proof_upload_ip', $ip),
            RateLimiter::PROOF_UPLOAD_IP_MAX,
            RateLimiter::PROOF_UPLOAD_IP_WINDOW
        );
        if (!$ipLimit['allowed']) {
            return $this->tooManyRequests($response, $ipLimit['retry_after']);
        }

        $oversizedError = $this->storage->detectOversizedPost($request);
        if ($oversizedError !== null) {
            return $this->json($response, ['error' => $oversizedError], 413);
        }

        $data = (array) ($request->getParsedBody() ?? []);
        $reference = strtoupper(trim((string) ($args['ref'] ?? '')));
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $paymentReference = trim((string) ($data['payment_reference'] ?? ''));

        if ($reference === '' || $email === '' || $paymentReference === '') {
            return $this->json(
                $response,
                ['error' => 'Booking reference, email, and payment reference (UTR) are required.'],
                400
            );
        }

        if (strlen($paymentReference) > 100) {
            return $this->json($response, ['error' => 'Payment reference must be 100 characters or less.'], 400);
        }

        $booking = Booking::with('property')
            ->where('reference', $reference)
            ->whereRaw('LOWER(email) = ?', [$email])
            ->first();

        if (!$booking) {
            return $this->json(
                $response,
                ['error' => 'No booking found matching that reference and email address.'],
                404
            );
        }

        if ($booking->status !== Booking::STATUS_PENDING_PAYMENT) {
            return $this->json(
                $response,
                ['error' => 'Payment proof can only be submitted while booking is Pending Payment.'],
                422
            );
        }

        if ($booking->isExpired()) {
            return $this->json($response, ['error' => 'This booking hold has expired.'], 422);
        }

        $uploadedFiles = $request->getUploadedFiles();
        $proofFile = $uploadedFiles['payment_proof'] ?? null;
        $storedProofPath = null;

        try {
            if ($proofFile instanceof UploadedFileInterface && $proofFile->getError() !== UPLOAD_ERR_NO_FILE) {
                $stored = $this->storage->storeUploadedFile($proofFile, 'payment_proof');
                $storedProofPath = $stored['relative_path'];
            }

            $updates = ['payment_reference' => $paymentReference];
            if ($storedProofPath !== null) {
                $updates['payment_proof_path'] = $storedProofPath;
                $updates['payment_proof_deleted_at'] = null;
            }

            $this->statusService->transition(
                $booking,
                Booking::STATUS_PROCESSING,
                null,
                'Guest submitted offline payment reference.',
                $updates
            );
        } catch (RuntimeException | DomainException | InvalidArgumentException $e) {
            if ($storedProofPath !== null) {
                $this->storage->delete($storedProofPath);
            }
            $code = $e->getCode();
            $status = in_array($code, [400, 413, 422], true) ? $code : 400;

            return $this->json($response, ['error' => $e->getMessage()], $status);
        }

        $this->sendBookingEmail(
            $booking->email,
            "Payment Proof Received ({$booking->reference})",
            'emails/bookings/payment-proof-received.html.twig',
            [
                'booking' => $this->emailBookingData($booking),
                'property' => $this->emailPropertyData($booking->property),
            ],
            $booking
        );

        return $this->json($response, [
            'success' => true,
            'message' => 'Payment reference submitted. Status is now Processing.',
            'booking' => $booking->toPublicArray(),
        ]);
    }

    public function lookup(Request $request, Response $response): Response
    {
        if (!$this->isModuleEnabled()) {
            return $this->json($response, ['error' => 'Online booking is currently unavailable.'], 503);
        }

        $ip = $this->getClientIp($request);
        $ipLimit = $this->rateLimiter->attempt(
            RateLimiter::key('lookup_ip', $ip),
            RateLimiter::LOOKUP_IP_MAX,
            RateLimiter::LOOKUP_IP_WINDOW
        );
        if (!$ipLimit['allowed']) {
            return $this->tooManyRequests($response, $ipLimit['retry_after']);
        }

        $data = (array) ($request->getParsedBody() ?? []);
        $reference = strtoupper(trim((string) ($data['reference'] ?? '')));
        $email = strtolower(trim((string) ($data['email'] ?? '')));

        if ($reference === '' || $email === '') {
            return $this->json($response, ['error' => 'Booking reference and email are required.'], 400);
        }

        $booking = Booking::with(['property', 'events'])
            ->where('reference', $reference)
            ->whereRaw('LOWER(email) = ?', [$email])
            ->first();

        // Identical generic error whether reference does not exist or email does not match.
        if (!$booking) {
            return $this->json(
                $response,
                ['error' => 'No booking found matching that reference and email address.'],
                404
            );
        }

        return $this->json($response, [
            'booking' => $booking->toPublicArray(),
            'property' => $booking->property ? [
                'title' => $booking->property->title,
                'slug' => $booking->property->slug,
                'district' => $booking->property->district,
                'address' => $booking->property->address,
                'map_url' => $booking->property->map_url,
                'rates' => $booking->property->rates->map(fn (\App\Models\PropertyRate $r) => [
                    'label' => $r->label,
                    'amount' => (float) $r->amount,
                ])->values()->toArray(),
            ] : null,
            // Shown while the advance is unpaid, and again after confirmation while a balance is still due.
            'payment_account' => $this->lookupNeedsPaymentAccount($booking) && $booking->property
                ? $this->publicPaymentAccount($booking->property)
                : null,
            'events' => $booking->events->map(fn (BookingEvent $e) => $e->toPublicArray())->toArray(),
        ]);
    }

    private function lookupNeedsPaymentAccount(Booking $booking): bool
    {
        if ($booking->status === Booking::STATUS_PENDING_PAYMENT) {
            return true;
        }

        return $booking->status === Booking::STATUS_CONFIRMED && (float) $booking->balance_amount > 0;
    }

    public function adminIndex(Request $request, Response $response): Response
    {
        $params = $request->getQueryParams();
        $query = Booking::with('property')->orderBy('created_at', 'desc');

        if (!empty($params['status']) && in_array($params['status'], Booking::STATUSES, true)) {
            $query->where('status', $params['status']);
        }

        if (!empty($params['property_id'])) {
            $query->where('property_id', (int) $params['property_id']);
        }

        // test=only shows Dev Mode test bookings; test=exclude hides them. Default shows both.
        if (($params['test'] ?? '') === 'only') {
            $query->testOnly();
        } elseif (($params['test'] ?? '') === 'exclude') {
            $query->live();
        }

        if (!empty($params['search'])) {
            $search = trim((string) $params['search']);
            $query->where(function ($q) use ($search) {
                $q->where('reference', 'like', "%{$search}%")
                    ->orWhere('guest_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $bookings = $query->get();

        return $this->json($response, [
            'bookings' => $bookings->map(fn (Booking $b) => $this->formatAdminSummary($b))->toArray(),
            'total' => $bookings->count(),
            'statuses' => Booking::STATUSES,
        ]);
    }

    public function adminStats(Request $request, Response $response): Response
    {
        return $this->json($response, [
            'total' => Booking::live()->count(),
            'pending_payment' => Booking::live()->where('status', Booking::STATUS_PENDING_PAYMENT)->count(),
            'processing' => Booking::live()->where('status', Booking::STATUS_PROCESSING)->count(),
            'confirmed' => Booking::live()->where('status', Booking::STATUS_CONFIRMED)->count(),
            'completed' => Booking::live()->where('status', Booking::STATUS_COMPLETED)->count(),
            'cancelled' => Booking::live()->where('status', Booking::STATUS_CANCELLED)->count(),
            'expired' => Booking::live()->where('status', Booking::STATUS_EXPIRED)->count(),
            'test' => Booking::testOnly()->count(),
        ]);
    }

    public function adminShow(Request $request, Response $response, array $args): Response
    {
        $booking = Booking::with(['property', 'events.actor', 'verifiedByUser', 'cancelledByUser'])
            ->find($args['id']);

        if (!$booking) {
            return $this->json($response, ['error' => 'Booking not found'], 404);
        }

        return $this->json($response, [
            'booking' => $this->formatAdminDetail($booking),
        ]);
    }

    public function adminVerify(Request $request, Response $response, array $args): Response
    {
        $booking = Booking::with('property')->find($args['id']);
        if (!$booking) {
            return $this->json($response, ['error' => 'Booking not found'], 404);
        }

        $data = (array) ($request->getParsedBody() ?? []);
        $note = trim((string) ($data['note'] ?? 'Payment verified by admin.'));
        $userId = $request->getAttribute('user_id');

        $balanceDueAt = Carbon::now()->addHours(
            max(1, ModuleSetting::getInt(ModuleSetting::KEY_BALANCE_DUE_HOURS, 48))
        );

        try {
            $this->statusService->transition(
                $booking,
                Booking::STATUS_CONFIRMED,
                $userId !== null ? (int) $userId : null,
                $note !== '' ? $note : 'Payment verified by admin.',
                ['balance_due_at' => $balanceDueAt]
            );
        } catch (DomainException | InvalidArgumentException $e) {
            $code = $e->getCode();
            $status = in_array($code, [400, 422], true) ? $code : 422;

            return $this->json($response, ['error' => $e->getMessage()], $status);
        }

        $this->sendBookingEmail(
            $booking->email,
            "Booking Confirmed ({$booking->reference})",
            'emails/bookings/confirmed.html.twig',
            [
                'booking' => $this->emailBookingData($booking),
                'property' => $this->emailPropertyData($booking->property),
            ],
            $booking
        );

        $booking->load(['property', 'events.actor', 'verifiedByUser', 'cancelledByUser']);

        return $this->json($response, [
            'success' => true,
            'message' => 'Booking verified and confirmed.',
            'booking' => $this->formatAdminDetail($booking),
        ]);
    }

    public function adminCancel(Request $request, Response $response, array $args): Response
    {
        $booking = Booking::with('property')->find($args['id']);
        if (!$booking) {
            return $this->json($response, ['error' => 'Booking not found'], 404);
        }

        $data = (array) ($request->getParsedBody() ?? []);
        $reason = trim((string) ($data['reason'] ?? ''));
        $refundNote = trim((string) ($data['refund_note'] ?? ''));
        $userId = $request->getAttribute('user_id');

        try {
            $this->statusService->transition(
                $booking,
                Booking::STATUS_CANCELLED,
                $userId !== null ? (int) $userId : null,
                $reason,
                [
                    'cancelled_reason' => $reason,
                    'refund_note' => $refundNote !== '' ? $refundNote : null,
                ]
            );
        } catch (DomainException | InvalidArgumentException $e) {
            $code = $e->getCode();
            $status = in_array($code, [400, 422], true) ? $code : 422;

            return $this->json($response, ['error' => $e->getMessage()], $status);
        }

        $this->sendBookingEmail(
            $booking->email,
            "Booking Cancelled ({$booking->reference})",
            'emails/bookings/cancelled.html.twig',
            [
                'booking' => $this->emailBookingData($booking),
                'property' => $this->emailPropertyData($booking->property),
            ],
            $booking
        );

        $booking->load(['property', 'events.actor', 'verifiedByUser', 'cancelledByUser']);

        return $this->json($response, [
            'success' => true,
            'message' => 'Booking cancelled.',
            'booking' => $this->formatAdminDetail($booking),
        ]);
    }

    public function adminDownloadFile(Request $request, Response $response, array $args): Response
    {
        $booking = Booking::find($args['id']);
        if (!$booking) {
            return $this->json($response, ['error' => 'Booking not found'], 404);
        }

        $type = (string) ($args['type'] ?? '');
        if ($type === 'id_proof') {
            $relPath = $booking->id_proof_deleted_at === null ? $booking->id_proof_path : null;
        } elseif ($type === 'payment_proof') {
            $relPath = $booking->payment_proof_deleted_at === null ? $booking->payment_proof_path : null;
        } else {
            return $this->json($response, ['error' => 'Invalid file type'], 400);
        }

        if (empty($relPath)) {
            return $this->json($response, ['error' => 'File not available'], 404);
        }

        $absPath = $this->storage->resolvePath((string) $relPath);
        if ($absPath === null) {
            return $this->json($response, ['error' => 'File not found on disk'], 404);
        }

        $mime = $this->storage->detectMimeType($absPath) ?: 'application/octet-stream';
        $ext = strtolower(pathinfo($absPath, PATHINFO_EXTENSION)) ?: 'bin';
        $safeDownloadName = sprintf('%s_%s.%s', $booking->reference, $type, $ext);

        $fh = fopen($absPath, 'rb');
        if ($fh === false) {
            return $this->json($response, ['error' => 'Unable to read file'], 500);
        }

        return $response
            ->withBody(new Stream($fh))
            ->withHeader('Content-Type', $mime)
            ->withHeader('Content-Disposition', 'inline; filename="' . $safeDownloadName . '"')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'no-store');
    }

    private function isModuleEnabled(): bool
    {
        return ModuleSetting::getBool(ModuleSetting::KEY_MODULE_ENABLED, false);
    }

    private function getPaymentInstructions(Property $property): ?array
    {
        if (!ModuleSetting::getBool(ModuleSetting::KEY_OFFLINE_PAYMENT_ENABLED, true)) {
            return null;
        }

        $account = (new PaymentAccountResolver($this->crypto))->resolve($property);

        return [
            'bank_account_name' => $account['account_name'],
            'bank_name' => $account['bank_branch'],
            'bank_account_number' => $account['account_number'],
            'bank_ifsc' => $account['ifsc'],
            'upi_id' => $account['upi_id'],
            'upi_number' => $account['upi_number'],
            'upi_qr_url' => $account['upi_qr_url'],
        ];
    }

    private function sendBookingEmail(
        string $recipient,
        string $subject,
        string $template,
        array $context,
        ?Booking $booking = null
    ): bool {
        // Dev Mode test bookings send guest email only when dev emails are on, marked [TEST].
        if ($booking !== null && $booking->is_test) {
            if (!self::devModeSendsEmail()) {
                return false;
            }
            $subject = '[TEST] ' . $subject;
        }

        try {
            return $this->mailer->sendTemplate($recipient, $subject, $template, $context);
        } catch (RuntimeException $e) {
            $this->logger->warning('Booking notification email skipped or failed', [
                'template' => $template,
                'exception' => get_class($e),
            ]);

            return false;
        }
    }

    private function emailBookingData(Booking $booking): array
    {
        return [
            'reference' => $booking->reference,
            'guest_name' => $booking->guest_name,
            'check_in' => $booking->check_in?->format('Y-m-d'),
            'check_out' => $booking->check_out?->format('Y-m-d'),
            'nights' => (int) $booking->nights,
            'total_amount' => (float) $booking->total_amount,
            'advance_amount' => $booking->advance_amount !== null ? (float) $booking->advance_amount : null,
            'balance_amount' => $booking->balance_amount !== null ? (float) $booking->balance_amount : null,
            'balance_due_at_display' => $booking->balance_due_at?->format('d M Y, h:i A') ?? '',
            'balance_due_hours' => max(1, ModuleSetting::getInt(ModuleSetting::KEY_BALANCE_DUE_HOURS, 48)),
            'payment_reference' => $booking->payment_reference,
            'cancelled_reason' => $booking->cancelled_reason,
            'refund_note' => $booking->refund_note,
        ];
    }

    private function emailPropertyData(?Property $property): array
    {
        if ($property === null) {
            return ['title' => 'Property', 'district' => '', 'address' => '', 'map_url' => null];
        }

        return [
            'title' => $property->title,
            'district' => $property->district,
            'address' => $property->address,
            'map_url' => $property->map_url,
            'rates' => $property->rates->map(fn (PropertyRate $r) => [
                'label' => $r->label,
                'amount' => (float) $r->amount,
            ])->values()->toArray(),
        ];
    }

    private function formatAdminSummary(Booking $booking): array
    {
        return [
            'id' => $booking->id,
            'reference' => $booking->reference,
            'is_test' => (bool) $booking->is_test,
            'property_id' => (int) $booking->property_id,
            'property_title' => $booking->property?->title,
            'guest_name' => $booking->guest_name,
            'email' => $booking->email,
            'phone' => $booking->phone,
            'check_in' => $booking->check_in?->format('Y-m-d'),
            'check_out' => $booking->check_out?->format('Y-m-d'),
            'nights' => (int) $booking->nights,
            'total_amount' => (float) $booking->total_amount,
            'advance_amount' => $booking->advance_amount !== null ? (float) $booking->advance_amount : null,
            'balance_amount' => $booking->balance_amount !== null ? (float) $booking->balance_amount : null,
            'status' => $booking->status,
            'status_label' => $booking->getStatusLabel(),
            'payment_reference' => $booking->payment_reference,
            'created_at' => $booking->created_at?->format('Y-m-d H:i:s'),
        ];
    }

    private function formatAdminDetail(Booking $booking): array
    {
        return [
            'id' => $booking->id,
            'reference' => $booking->reference,
            'is_test' => (bool) $booking->is_test,
            'property_id' => (int) $booking->property_id,
            'property_title' => $booking->property?->title,
            'property_district' => $booking->property?->district,
            'check_in' => $booking->check_in?->format('Y-m-d'),
            'check_out' => $booking->check_out?->format('Y-m-d'),
            'nights' => (int) $booking->nights,
            'price_per_day' => (float) $booking->price_per_day,
            'total_amount' => (float) $booking->total_amount,
            'advance_amount' => $booking->advance_amount !== null ? (float) $booking->advance_amount : null,
            'balance_amount' => $booking->balance_amount !== null ? (float) $booking->balance_amount : null,
            'balance_due_at' => $booking->balance_due_at?->format('Y-m-d H:i:s'),
            'guest_name' => $booking->guest_name,
            'phone' => $booking->phone,
            'email' => $booking->email,
            'purpose' => $booking->purpose,
            'guests_count' => (int) $booking->guests_count,
            'status' => $booking->status,
            'status_label' => $booking->getStatusLabel(),
            'can_cancel' => $booking->canBeCancelledByAdmin(),
            'can_verify' => $booking->status === Booking::STATUS_PROCESSING,
            'payment_method' => $booking->payment_method,
            'payment_reference' => $booking->payment_reference,
            'has_id_proof' => !empty($booking->id_proof_path) && $booking->id_proof_deleted_at === null,
            'has_payment_proof' => !empty($booking->payment_proof_path) && $booking->payment_proof_deleted_at === null,
            'id_proof_deleted_at' => $booking->id_proof_deleted_at?->format('Y-m-d H:i:s'),
            'payment_proof_deleted_at' => $booking->payment_proof_deleted_at?->format('Y-m-d H:i:s'),
            'expires_at' => $booking->expires_at?->format('Y-m-d H:i:s'),
            'cancelled_reason' => $booking->cancelled_reason,
            'cancelled_by' => $booking->cancelledByUser?->full_name,
            'cancelled_at' => $booking->cancelled_at?->format('Y-m-d H:i:s'),
            'refund_note' => $booking->refund_note,
            'verified_by' => $booking->verifiedByUser?->full_name,
            'verified_at' => $booking->verified_at?->format('Y-m-d H:i:s'),
            'events' => $booking->events->map(fn (BookingEvent $e) => [
                'from_status' => $e->from_status,
                'to_status' => $e->to_status,
                'actor' => $e->actor?->full_name ?? 'System / Guest',
                'note' => $e->note,
                'created_at' => $e->created_at?->format('Y-m-d H:i:s'),
            ])->toArray(),
            'created_at' => $booking->created_at?->format('Y-m-d H:i:s'),
        ];
    }

    private function generateUniqueReference(): string
    {
        for ($i = 0; $i < 10; $i++) {
            $ref = Booking::generateReference();
            if (!Booking::where('reference', $ref)->exists()) {
                return $ref;
            }
        }

        throw new RuntimeException('Unable to generate unique booking reference.', 500);
    }

    private function getClientIp(Request $request): string
    {
        $server = $request->getServerParams();
        $ip = trim((string) ($server['REMOTE_ADDR'] ?? ''));

        return $ip !== '' ? $ip : '127.0.0.1';
    }

    private function tooManyRequests(Response $response, int $retryAfter): Response
    {
        $response->getBody()->write((string) json_encode([
            'error' => 'Too many requests. Please try again later.',
            'retry_after' => $retryAfter,
        ]));

        return $response
            ->withStatus(429)
            ->withHeader('Retry-After', (string) $retryAfter)
            ->withHeader('Content-Type', 'application/json');
    }

    private function json(Response $response, array $payload, int $status = 200): Response
    {
        $response->getBody()->write((string) json_encode($payload));

        return $response->withStatus($status)->withHeader('Content-Type', 'application/json');
    }
}
