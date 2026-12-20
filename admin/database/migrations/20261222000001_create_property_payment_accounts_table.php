<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Per-property bank and UPI details. When use_global is set, or no account
 * number is stored, guests are shown the global Booking Settings account.
 * account_number_enc holds the encrypted account number (SettingsCrypto).
 */
final class CreatePropertyPaymentAccountsTable extends AbstractMigration
{
    public function up(): void
    {
        $this->table('property_payment_accounts')
            ->addColumn('property_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('use_global', 'boolean', ['default' => true, 'null' => false])
            ->addColumn('account_name', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('account_number_enc', 'text', ['null' => true])
            ->addColumn('bank_branch', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('ifsc', 'string', ['limit' => 11, 'null' => true])
            ->addColumn('upi_id', 'string', ['limit' => 100, 'null' => true])
            ->addColumn('upi_number', 'string', ['limit' => 20, 'null' => true])
            ->addColumn('upi_qr_path', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'timestamp', [
                'default' => 'CURRENT_TIMESTAMP',
                'update' => 'CURRENT_TIMESTAMP',
            ])
            ->addIndex(['property_id'], ['unique' => true, 'name' => 'uq_property_payment_accounts_property'])
            ->addForeignKey('property_id', 'properties', 'id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
    }

    public function down(): void
    {
        $this->table('property_payment_accounts')->drop()->save();
    }
}
