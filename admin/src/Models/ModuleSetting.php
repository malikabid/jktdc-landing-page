<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ModuleSetting extends Model
{
    protected $table = 'module_settings';

    public $timestamps = false;

    protected $fillable = [
        'key',
        'value',
        'is_secret',
        'updated_by',
        'updated_at',
    ];

    protected $casts = [
        'is_secret' => 'boolean',
        'updated_by' => 'integer',
        'updated_at' => 'datetime',
    ];

    public const KEY_MODULE_ENABLED = 'module_enabled';
    public const KEY_OFFLINE_PAYMENT_ENABLED = 'offline_payment_enabled';
    public const KEY_BANK_ACCOUNT_NAME = 'bank_account_name';
    public const KEY_BANK_NAME = 'bank_name';
    public const KEY_BANK_ACCOUNT_NUMBER = 'bank_account_number';
    public const KEY_BANK_IFSC = 'bank_ifsc';
    public const KEY_UPI_ID = 'upi_id';
    public const KEY_HOLD_HOURS = 'hold_hours';
    public const KEY_OTP_EXPIRY_MINUTES = 'otp_expiry_minutes';
    public const KEY_OTP_MAX_ATTEMPTS = 'otp_max_attempts';
    public const KEY_DEV_MODE = 'dev_mode';
    public const KEY_DEV_MODE_BANNER_TEXT = 'dev_mode_banner_text';
    public const KEY_DEV_MODE_SEND_EMAIL = 'dev_mode_send_email';
    public const KEY_SHOW_UNAVAILABLE_DATES = 'show_unavailable_dates';
    public const KEY_BALANCE_DUE_HOURS = 'balance_due_hours';
    public const DEV_MODE_BANNER_TEXT_DEFAULT = 'DEV MODE IS ON. Bookings and payments made on this site are NOT VALID.';
    public const DEV_MODE_BANNER_TEXT_MAX_LENGTH = 200;
    public const KEY_ID_PROOF_RETENTION_DAYS = 'id_proof_retention_days';
    public const KEY_CANCELLED_EXPIRED_ID_RETENTION_DAYS = 'cancelled_expired_id_retention_days';
    public const KEY_PAYMENT_PROOF_RETENTION_DAYS = 'payment_proof_retention_days';
    public const KEY_GUEST_MIN_LEAD_DAYS = 'guest_min_lead_days';
    public const KEY_SMTP_HOST = 'smtp_host';
    public const KEY_SMTP_DEBUG_ERRORS = 'smtp_debug_errors';
    public const KEY_SMTP_PORT = 'smtp_port';
    public const KEY_SMTP_ENCRYPTION = 'smtp_encryption';
    public const KEY_SMTP_USERNAME = 'smtp_username';
    public const KEY_SMTP_PASSWORD = 'smtp_password';
    public const KEY_MAIL_FROM_ADDRESS = 'mail_from_address';
    public const KEY_MAIL_FROM_NAME = 'mail_from_name';

    public const SECRET_KEYS = [
        self::KEY_BANK_ACCOUNT_NUMBER,
        self::KEY_SMTP_PASSWORD,
    ];

    public const PUBLIC_CONFIG_KEYS = [
        self::KEY_MODULE_ENABLED,
        self::KEY_OFFLINE_PAYMENT_ENABLED,
        self::KEY_HOLD_HOURS,
        self::KEY_OTP_EXPIRY_MINUTES,
        self::KEY_GUEST_MIN_LEAD_DAYS,
        self::KEY_BALANCE_DUE_HOURS,
        self::KEY_DEV_MODE,
        self::KEY_DEV_MODE_BANNER_TEXT,
        self::KEY_SHOW_UNAVAILABLE_DATES,
    ];

    public const DEFAULTS = [
        self::KEY_MODULE_ENABLED => 'false',
        self::KEY_OFFLINE_PAYMENT_ENABLED => 'true',
        self::KEY_BANK_ACCOUNT_NAME => '',
        self::KEY_BANK_NAME => '',
        self::KEY_BANK_ACCOUNT_NUMBER => '',
        self::KEY_BANK_IFSC => '',
        self::KEY_UPI_ID => '',
        self::KEY_HOLD_HOURS => '24',
        self::KEY_OTP_EXPIRY_MINUTES => '10',
        self::KEY_OTP_MAX_ATTEMPTS => '5',
        self::KEY_DEV_MODE => 'false',
        self::KEY_DEV_MODE_BANNER_TEXT => self::DEV_MODE_BANNER_TEXT_DEFAULT,
        self::KEY_DEV_MODE_SEND_EMAIL => 'false',
        self::KEY_SHOW_UNAVAILABLE_DATES => 'false',
        self::KEY_SMTP_DEBUG_ERRORS => 'false',
        self::KEY_ID_PROOF_RETENTION_DAYS => '30',
        self::KEY_CANCELLED_EXPIRED_ID_RETENTION_DAYS => '15',
        self::KEY_PAYMENT_PROOF_RETENTION_DAYS => '90',
        self::KEY_GUEST_MIN_LEAD_DAYS => '3',
        self::KEY_BALANCE_DUE_HOURS => '48',
        self::KEY_SMTP_HOST => '',
        self::KEY_SMTP_PORT => '587',
        self::KEY_SMTP_ENCRYPTION => 'tls',
        self::KEY_SMTP_USERNAME => '',
        self::KEY_SMTP_PASSWORD => '',
        self::KEY_MAIL_FROM_ADDRESS => '',
        self::KEY_MAIL_FROM_NAME => 'Kashmir Tourism',
    ];

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public static function getValue(string $key, ?string $default = null): string
    {
        $row = self::where('key', $key)->first();
        if ($row !== null && $row->value !== null) {
            return (string) $row->value;
        }

        if ($default !== null) {
            return $default;
        }

        return (string) (self::DEFAULTS[$key] ?? '');
    }

    public static function getBool(string $key, bool $default = false): bool
    {
        $val = strtolower(trim(self::getValue($key, $default ? 'true' : 'false')));
        return in_array($val, ['1', 'true', 'yes', 'on'], true);
    }

    public static function getInt(string $key, int $default = 0): int
    {
        $raw = self::getValue($key, (string) $default);
        return (int) $raw;
    }

    /**
     * Public configuration allowed by section 6 (never exposes bank, SMTP, or retention).
     */
    public static function getPublicConfig(): array
    {
        return [
            'module_enabled' => self::getBool(self::KEY_MODULE_ENABLED, false),
            'offline_payment_enabled' => self::getBool(self::KEY_OFFLINE_PAYMENT_ENABLED, true),
            'hold_hours' => self::getInt(self::KEY_HOLD_HOURS, 24),
            'otp_expiry_minutes' => self::getInt(self::KEY_OTP_EXPIRY_MINUTES, 10),
            'guest_min_lead_days' => self::getInt(self::KEY_GUEST_MIN_LEAD_DAYS, 3),
            'balance_due_hours' => self::getInt(self::KEY_BALANCE_DUE_HOURS, 48),
            'dev_mode' => self::getBool(self::KEY_DEV_MODE, false),
            'dev_mode_banner_text' => self::getDevModeBannerText(),
            'show_unavailable_dates' => self::getBool(self::KEY_SHOW_UNAVAILABLE_DATES, false),
        ];
    }

    /**
     * Plain-text banner message. Falls back to the default if the stored value is empty.
     */
    public static function getDevModeBannerText(): string
    {
        $value = trim((string) (self::getValue(self::KEY_DEV_MODE_BANNER_TEXT) ?? ''));

        return $value !== '' ? $value : self::DEV_MODE_BANNER_TEXT_DEFAULT;
    }

    public function toPublicArray(): array
    {
        if (!in_array($this->key, self::PUBLIC_CONFIG_KEYS, true) || $this->is_secret) {
            return [];
        }

        return [
            'key' => $this->key,
            'value' => $this->value,
        ];
    }
}
