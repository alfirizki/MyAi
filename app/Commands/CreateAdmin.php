<?php

namespace App\Commands;

use App\Libraries\Auth;
use App\Libraries\Util;
use App\Libraries\Workspaces;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class CreateAdmin extends BaseCommand
{
    protected $group = 'ChatAI';
    protected $name = 'chatai:create-admin';
    protected $description = 'Buat (atau promosikan) akun admin. Kata sandi dibaca dari prompt atau env CHATAI_ADMIN_PASSWORD.';
    protected $usage = 'chatai:create-admin --email admin@contoh.id [--workspace "Workspace Utama"] [--plan business]';
    protected $options = ['--email' => 'Email admin', '--workspace' => 'Nama workspace (default: Workspace Utama)', '--plan' => 'Kode paket workspace (default: business)'];

    public function run(array $params)
    {
        $email = Util::normalizeEmail(CLI::getOption('email') ?: CLI::prompt('Email admin', null, 'required'));
        if (! Util::validEmail($email)) {
            CLI::error('Email tidak valid.');

            return EXIT_ERROR;
        }
        $password = getenv('CHATAI_ADMIN_PASSWORD') ?: '';
        if ($password === '') {
            CLI::write('Kata sandi (min. 12 karakter, tidak ditampilkan):');
            $password = $this->readHidden();
        }
        try {
            Auth::assertPasswordPolicy($password, $email);
        } catch (\Throwable $e) {
            CLI::error($e->getMessage());

            return EXIT_ERROR;
        }
        $db = db_connect();
        $db->transStart();
        $user = Auth::findByEmail($email);
        if ($user) {
            $db->table('users')->where('id', $user['id'])->update(['role' => 'admin', 'active' => 1, 'password_hash' => Auth::hashPassword($password), 'email_verified_at' => $user['email_verified_at'] ?? Util::now(), 'updated_at' => Util::now()]);
            $id = (int) $user['id'];
            Auth::bumpVersion($id, false);
            CLI::write('Akun ' . $email . ' dipromosikan menjadi admin & kata sandi diperbarui.', 'green');
        } else {
            $db->table('users')->insert(['email' => $email, 'password_hash' => Auth::hashPassword($password), 'role' => 'admin', 'active' => 1, 'auth_version' => 1, 'email_verified_at' => Util::now(), 'created_at' => Util::now(), 'updated_at' => Util::now()]);
            $id = (int) $db->insertID();
            CLI::write('Admin ' . $email . ' dibuat.', 'green');
        }
        if (! $db->table('workspace_members')->where('user_id', $id)->countAllResults()) {
            $ws = Workspaces::create($id, CLI::getOption('workspace') ?: 'Workspace Utama', CLI::getOption('plan') ?: 'business');
            $db->table('users')->where('id', $id)->update(['current_workspace_id' => $ws['id']]);
            CLI::write('Workspace "' . $ws['name'] . '" dibuat.');
        }
        $db->transComplete();
        db_connect()->table('audit_logs')->insert(['actor_user_id' => null, 'action' => 'cli.create_admin', 'target_type' => 'user', 'target_id' => $id, 'details_json' => '{}', 'correlation_id' => Util::token(16), 'ip' => 'cli', 'created_at' => Util::now()]);

        return EXIT_SUCCESS;
    }

    private function readHidden(): string
    {
        if (DIRECTORY_SEPARATOR === '/' && stream_isatty(STDIN)) {
            shell_exec('stty -echo');
            $value = rtrim((string) fgets(STDIN), "\r\n");
            shell_exec('stty echo');
            CLI::newLine();

            return $value;
        }

        return rtrim((string) fgets(STDIN), "\r\n");
    }
}
