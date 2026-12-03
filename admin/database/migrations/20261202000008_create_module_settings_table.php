<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateModuleSettingsTable extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('module_settings');
        $table
            ->addColumn('key', 'string', ['limit' => 100, 'null' => false])
            ->addColumn('value', 'text', ['null' => true])
            ->addColumn('is_secret', 'boolean', ['default' => false, 'null' => false])
            ->addColumn('updated_by', 'integer', ['null' => true, 'signed' => false])
            ->addColumn('updated_at', 'timestamp', [
                'default' => 'CURRENT_TIMESTAMP',
                'update' => 'CURRENT_TIMESTAMP',
            ])
            ->addIndex(['key'], ['unique' => true])
            ->addForeignKey('updated_by', 'users', 'id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->create();
    }

    public function down(): void
    {
        $this->table('module_settings')->drop()->save();
    }
}
