<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateSettingsAuditTable extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('settings_audit');
        $table
            ->addColumn('key', 'string', ['limit' => 100, 'null' => false])
            ->addColumn('actor_user_id', 'integer', ['null' => true, 'signed' => false])
            ->addColumn('changed_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addColumn('action', 'enum', [
                'values' => ['set', 'cleared'],
                'null' => false,
            ])
            ->addIndex(['key'])
            ->addIndex(['actor_user_id'])
            ->addIndex(['changed_at'])
            ->addForeignKey('actor_user_id', 'users', 'id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->create();
    }

    public function down(): void
    {
        $this->table('settings_audit')->drop()->save();
    }
}
