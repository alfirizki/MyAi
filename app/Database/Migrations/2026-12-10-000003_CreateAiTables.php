<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Provider, model, percakapan, pesan, lampiran, dokumen, dan share snapshot. */
class CreateAiTables extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'              => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'name'            => ['type' => 'VARCHAR', 'constraint' => 100],
            'url'             => ['type' => 'VARCHAR', 'constraint' => 255],
            'api_key_enc'     => ['type' => 'TEXT', 'null' => true],
            'active'          => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'last_status'     => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
            'last_error'      => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'last_checked_at' => ['type' => 'DATETIME', 'null' => true],
            'created_at'      => ['type' => 'DATETIME', 'null' => true],
            'updated_at'      => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->createTable('providers', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'id'             => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'provider_id'    => ['type' => 'INT', 'unsigned' => true],
            'upstream'       => ['type' => 'VARCHAR', 'constraint' => 190],
            'name'           => ['type' => 'VARCHAR', 'constraint' => 190],
            'active'         => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'is_default'     => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'vision_enabled' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'synced_at'      => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['provider_id', 'upstream']);
        $this->forge->addForeignKey('provider_id', 'providers', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('models', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'id'           => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'uuid'         => ['type' => 'CHAR', 'constraint' => 36],
            'user_id'      => ['type' => 'INT', 'unsigned' => true],
            'workspace_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'title'        => ['type' => 'VARCHAR', 'constraint' => 190],
            'pinned'       => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'archived'     => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'created_at'   => ['type' => 'DATETIME', 'null' => true],
            'updated_at'   => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('uuid');
        $this->forge->addKey(['user_id', 'workspace_id', 'updated_at']);
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('workspace_id', 'workspaces', 'id', 'CASCADE', 'SET NULL');
        $this->forge->createTable('conversations', true, ['ENGINE' => 'InnoDB']);
        $this->db->query('ALTER TABLE conversations ADD FULLTEXT INDEX ft_conversations_title (title)');

        $this->forge->addField([
            'id'              => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'conversation_id' => ['type' => 'INT', 'unsigned' => true],
            'role'            => ['type' => 'ENUM', 'constraint' => ['user', 'assistant']],
            'content'         => ['type' => 'MEDIUMTEXT'],
            'model_id'        => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'created_at'      => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['conversation_id', 'id']);
        $this->forge->addForeignKey('conversation_id', 'conversations', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('model_id', 'models', 'id', 'CASCADE', 'SET NULL');
        $this->forge->createTable('messages', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'id'             => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'public_id'      => ['type' => 'CHAR', 'constraint' => 32],
            'user_id'        => ['type' => 'INT', 'unsigned' => true],
            'message_id'     => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true],
            'original_name'  => ['type' => 'VARCHAR', 'constraint' => 190],
            'stored_name'    => ['type' => 'VARCHAR', 'constraint' => 80],
            'extension'      => ['type' => 'VARCHAR', 'constraint' => 10],
            'mime'           => ['type' => 'VARCHAR', 'constraint' => 120],
            'size'           => ['type' => 'INT', 'unsigned' => true],
            'kind'           => ['type' => 'ENUM', 'constraint' => ['image', 'document']],
            'extracted_text' => ['type' => 'MEDIUMTEXT', 'null' => true],
            'ocr_used'       => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'created_at'     => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('public_id');
        $this->forge->addKey(['user_id', 'created_at']);
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('message_id', 'messages', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('attachments', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'id'          => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'message_id'  => ['type' => 'BIGINT', 'unsigned' => true],
            'user_id'     => ['type' => 'INT', 'unsigned' => true],
            'name'        => ['type' => 'VARCHAR', 'constraint' => 60],
            'stored_name' => ['type' => 'VARCHAR', 'constraint' => 80],
            'mime'        => ['type' => 'VARCHAR', 'constraint' => 120],
            'size'        => ['type' => 'INT', 'unsigned' => true],
            'created_at'  => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('message_id');
        $this->forge->addKey(['user_id', 'created_at']);
        $this->forge->addForeignKey('message_id', 'messages', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('generated_documents', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'id'              => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'conversation_id' => ['type' => 'INT', 'unsigned' => true],
            'token_hash'      => ['type' => 'CHAR', 'constraint' => 64],
            'snapshot_json'   => ['type' => 'MEDIUMTEXT'],
            'expires_at'      => ['type' => 'DATETIME'],
            'revoked_at'      => ['type' => 'DATETIME', 'null' => true],
            'created_by'      => ['type' => 'INT', 'unsigned' => true],
            'created_at'      => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('token_hash');
        $this->forge->addKey('conversation_id');
        $this->forge->addForeignKey('conversation_id', 'conversations', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('created_by', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('conversation_shares', true, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        foreach (['conversation_shares', 'generated_documents', 'attachments', 'messages', 'conversations', 'models', 'providers'] as $table) {
            $this->forge->dropTable($table, true);
        }
    }
}
