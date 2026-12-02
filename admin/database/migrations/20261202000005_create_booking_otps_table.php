<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateBookingOtpsTable extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('booking_otps');
        $table
            ->addColumn('email', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('code_hash', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('expires_at', 'datetime', ['null' => false])
            ->addColumn('attempts', 'integer', ['signed' => false, 'default' => 0, 'null' => false])
            ->addColumn('consumed_at', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('ip', 'string', ['limit' => 45, 'null' => false])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['email', 'consumed_at'], ['name' => 'idx_booking_otps_email_consumed'])
            ->addIndex(['expires_at'])
            ->create();
    }

    public function down(): void
    {
        $this->table('booking_otps')->drop()->save();
    }
}
