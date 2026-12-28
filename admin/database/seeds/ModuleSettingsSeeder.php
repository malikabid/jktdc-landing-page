<?php

declare(strict_types=1);

use Phinx\Seed\AbstractSeed;

/**
 * Seeds default booking module settings idempotently.
 *
 * Deploys run `phinx seed:run` on every push, so existing keys are never
 * overwritten to preserve values configured by a super-admin.
 */
class ModuleSettingsSeeder extends AbstractSeed
{
    public function run(): void
    {
        $defaults = [
            ['key' => 'module_enabled', 'value' => 'false', 'is_secret' => 0],
            ['key' => 'offline_payment_enabled', 'value' => 'true', 'is_secret' => 0],
            ['key' => 'bank_account_name', 'value' => '', 'is_secret' => 0],
            ['key' => 'bank_name', 'value' => '', 'is_secret' => 0],
            ['key' => 'bank_account_number', 'value' => '', 'is_secret' => 1],
            ['key' => 'bank_ifsc', 'value' => '', 'is_secret' => 0],
            ['key' => 'upi_id', 'value' => '', 'is_secret' => 0],
            ['key' => 'hold_hours', 'value' => '24', 'is_secret' => 0],
            ['key' => 'otp_expiry_minutes', 'value' => '10', 'is_secret' => 0],
            ['key' => 'otp_max_attempts', 'value' => '5', 'is_secret' => 0],
            ['key' => 'id_proof_retention_days', 'value' => '30', 'is_secret' => 0],
            ['key' => 'cancelled_expired_id_retention_days', 'value' => '15', 'is_secret' => 0],
            ['key' => 'payment_proof_retention_days', 'value' => '90', 'is_secret' => 0],
            ['key' => 'guest_min_lead_days', 'value' => '3', 'is_secret' => 0],
            ['key' => 'balance_due_hours', 'value' => '48', 'is_secret' => 0],
            ['key' => 'smtp_host', 'value' => '', 'is_secret' => 0],
            ['key' => 'smtp_port', 'value' => '587', 'is_secret' => 0],
            ['key' => 'smtp_encryption', 'value' => 'tls', 'is_secret' => 0],
            ['key' => 'smtp_username', 'value' => '', 'is_secret' => 0],
            ['key' => 'smtp_password', 'value' => '', 'is_secret' => 1],
            ['key' => 'mail_from_address', 'value' => '', 'is_secret' => 0],
            ['key' => 'mail_from_name', 'value' => 'Kashmir Tourism', 'is_secret' => 0],
            ['key' => 'dev_mode', 'value' => 'false', 'is_secret' => 0],
            ['key' => 'smtp_debug_errors', 'value' => 'false', 'is_secret' => 0],
            ['key' => 'dev_mode_send_email', 'value' => 'false', 'is_secret' => 0],
            ['key' => 'show_unavailable_dates', 'value' => 'false', 'is_secret' => 0],
            ['key' => 'dev_mode_banner_text', 'value' => 'DEV MODE IS ON. Bookings and payments made on this site are NOT VALID.', 'is_secret' => 0],
        ];

        $inserted = 0;
        $skipped = 0;
        $now = date('Y-m-d H:i:s');
        $connection = $this->getAdapter()->getConnection();

        foreach ($defaults as $setting) {
            $stmt = $connection->prepare('SELECT id FROM module_settings WHERE `key` = ? LIMIT 1');
            $stmt->execute([$setting['key']]);
            if ($stmt->fetch() !== false) {
                $skipped++;
                continue;
            }

            $this->insert('module_settings', [
                'key' => $setting['key'],
                'value' => $setting['value'],
                'is_secret' => $setting['is_secret'],
                'updated_by' => null,
                'updated_at' => $now,
            ]);
            $inserted++;
        }

        echo "ModuleSettingsSeeder: {$inserted} inserted, {$skipped} skipped.\n";
    }
}
