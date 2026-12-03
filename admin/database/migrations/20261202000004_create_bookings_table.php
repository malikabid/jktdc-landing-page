<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateBookingsTable extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('bookings');
        $table
            ->addColumn('reference', 'string', ['limit' => 32, 'null' => false])
            ->addColumn('property_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('check_in', 'date', ['null' => false])
            ->addColumn('check_out', 'date', ['null' => false])
            ->addColumn('nights', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('price_per_day', 'decimal', ['precision' => 10, 'scale' => 2, 'null' => false])
            ->addColumn('total_amount', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => false])
            ->addColumn('guest_name', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('phone', 'string', ['limit' => 30, 'null' => false])
            ->addColumn('email', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('purpose', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('guests_count', 'integer', ['signed' => false, 'default' => 1, 'null' => false])
            ->addColumn('status', 'enum', [
                'values' => ['pending_payment', 'processing', 'confirmed', 'completed', 'cancelled', 'expired'],
                'default' => 'pending_payment',
                'null' => false,
            ])
            ->addColumn('payment_method', 'string', ['limit' => 50, 'null' => true, 'default' => 'offline'])
            ->addColumn('payment_reference', 'string', ['limit' => 100, 'null' => true])
            ->addColumn('payment_proof_path', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('payment_proof_deleted_at', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('id_proof_path', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('id_proof_deleted_at', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('expires_at', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('cancelled_reason', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('cancelled_by', 'integer', ['null' => true, 'signed' => false])
            ->addColumn('cancelled_at', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('refund_note', 'text', ['null' => true])
            ->addColumn('verified_by', 'integer', ['null' => true, 'signed' => false])
            ->addColumn('verified_at', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'timestamp', [
                'default' => 'CURRENT_TIMESTAMP',
                'update' => 'CURRENT_TIMESTAMP',
            ])
            ->addIndex(['reference'], ['unique' => true])
            ->addIndex(['property_id', 'check_in', 'check_out', 'status'], ['name' => 'idx_bookings_availability'])
            ->addIndex(['email'])
            ->addIndex(['status'])
            ->addIndex(['expires_at'])
            ->addForeignKey('property_id', 'properties', 'id', ['delete' => 'RESTRICT', 'update' => 'CASCADE'])
            ->addForeignKey('cancelled_by', 'users', 'id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->addForeignKey('verified_by', 'users', 'id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->create();
    }

    public function down(): void
    {
        $this->table('bookings')->drop()->save();
    }
}
