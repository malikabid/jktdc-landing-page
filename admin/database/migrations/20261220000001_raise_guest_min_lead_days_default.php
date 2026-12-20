<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Raises the guest minimum lead time from 1 to 3 days. Only rows still at the
 * old default are changed; an admin-chosen value is left alone. The seeder
 * skips existing keys, so it cannot apply this on its own.
 */
final class RaiseGuestMinLeadDaysDefault extends AbstractMigration
{
    public function up(): void
    {
        $this->execute(
            "UPDATE module_settings SET value = '3', updated_at = NOW()
             WHERE `key` = 'guest_min_lead_days' AND value = '1'"
        );
    }

    public function down(): void
    {
        $this->execute(
            "UPDATE module_settings SET value = '1', updated_at = NOW()
             WHERE `key` = 'guest_min_lead_days' AND value = '3'"
        );
    }
}
