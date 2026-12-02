<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateBookingEventsTable extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('booking_events');
        $table
            ->addColumn('booking_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('from_status', 'string', ['limit' => 30, 'null' => true])
            ->addColumn('to_status', 'string', ['limit' => 30, 'null' => false])
            ->addColumn('actor_user_id', 'integer', ['null' => true, 'signed' => false])
            ->addColumn('note', 'text', ['null' => true])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['booking_id'])
            ->addIndex(['actor_user_id'])
            ->addForeignKey('booking_id', 'bookings', 'id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('actor_user_id', 'users', 'id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->create();
    }

    public function down(): void
    {
        $this->table('booking_events')->drop()->save();
    }
}
