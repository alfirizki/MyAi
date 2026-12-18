<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Akun, sesi perangkat, riwayat login, token email, 2FA, dan session CI4. */
class CreateCoreTables extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'                   => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'email'                => ['type' => 'VARCHAR', 'constraint' => 190],
            'password_hash'        => ['type' => 'VARCHAR', 'constraint' => 255],
            'role'                 => ['type' => 'ENUM', 'constraint' => ['user', 'admin'], 'default' => 'user'],
            'active'               => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'monthly_token_limit'  => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true],
            'auth_version'         => ['type' => 'INT', 'unsigned' => true, 'default' => 1],
            'email_verified_at'    => ['type' => 'DATETIME', 'null' => true],
            'totp_secret'          => ['type' => 'TEXT', 'null' => true],
            'totp_pending_secret'  => ['type' => 'TEXT', 'null' => true],
            'totp_enabled'         => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'totp_last_step'       => ['type' => 'BIGINT', 'null' => true],
            'current_workspace_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'created_at'           => ['type' => 'DATETIME', 'null' => true],
            'updated_at'           => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('email');
        $this->forge->createTable('users', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'id'           => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'user_id'      => ['type' => 'INT', 'unsigned' => true],
            'token_hash'   => ['type' => 'CHAR', 'constraint' => 64],
            'auth_version' => ['type' => 'INT', 'unsigned' => true],
            'device'       => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'ip'           => ['type' => 'VARCHAR', 'constraint' => 45, 'null' => true],
            'created_at'   => ['type' => 'INT', 'unsigned' => true],
            'last_seen_at' => ['type' => 'INT', 'unsigned' => true],
            'revoked_at'   => ['type' => 'INT', 'unsigned' => true, 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('token_hash');
        $this->forge->addKey(['user_id', 'revoked_at']);
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('user_sessions', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'id'         => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'user_id'    => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'email'      => ['type' => 'VARCHAR', 'constraint' => 190],
            'outcome'    => ['type' => 'ENUM', 'constraint' => ['success', 'failed', 'registered', 'locked', 'two_factor_failed']],
            'device'     => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'ip'         => ['type' => 'VARCHAR', 'constraint' => 45, 'null' => true],
            'created_at' => ['type' => 'INT', 'unsigned' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['user_id', 'created_at']);
        $this->forge->addKey(['ip', 'created_at']);
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'SET NULL');
        $this->forge->createTable('login_history', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'id'         => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'user_id'    => ['type' => 'INT', 'unsigned' => true],
            'type'       => ['type' => 'ENUM', 'constraint' => ['verify', 'reset']],
            'token_hash' => ['type' => 'CHAR', 'constraint' => 64],
            'expires_at' => ['type' => 'DATETIME'],
            'used_at'    => ['type' => 'DATETIME', 'null' => true],
            'created_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('token_hash');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('email_tokens', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'id'        => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'user_id'   => ['type' => 'INT', 'unsigned' => true],
            'code_hash' => ['type' => 'CHAR', 'constraint' => 64],
            'used_at'   => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('user_id');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('totp_recovery_codes', true, ['ENGINE' => 'InnoDB']);

        // Tabel session CI4 (DatabaseHandler, MySQLi).
        $this->forge->addField([
            'id'         => ['type' => 'VARCHAR', 'constraint' => 128],
            'ip_address' => ['type' => 'VARCHAR', 'constraint' => 45],
            'timestamp'  => ['type' => 'TIMESTAMP', 'default' => new \CodeIgniter\Database\RawSql('CURRENT_TIMESTAMP')],
            'data'       => ['type' => 'BLOB'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('timestamp');
        $this->forge->createTable('ci_sessions', true, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        foreach (['ci_sessions', 'totp_recovery_codes', 'email_tokens', 'login_history', 'user_sessions', 'users'] as $table) {
            $this->forge->dropTable($table, true);
        }
    }
}
