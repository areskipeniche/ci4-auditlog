<?php

declare(strict_types=1);

namespace AuditLog\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateAuditLogs extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'action' => [
                'type'       => 'VARCHAR',
                'constraint' => 64,
            ],
            'table_name' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'record_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
                'null'       => true,
            ],
            'actor_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
                'null'       => true,
            ],
            'access_level' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'null'       => true,
            ],
            'roles' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'old_values' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'new_values' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'context' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'reverted_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'reverted_by' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
                'null'       => true,
            ],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('action');
        $this->forge->addKey('table_name');
        $this->forge->addKey('record_id');
        $this->forge->addKey('actor_id');
        $this->forge->addKey('access_level');
        $this->forge->addKey('created_at');
        $this->forge->createTable(config('AuditLog')->tableName, true);
    }

    public function down(): void
    {
        $this->forge->dropTable(config('AuditLog')->tableName, true);
    }
}
