<?php

namespace App\Commands;

use App\Libraries\Updater;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Pembaruan aplikasi dari GitHub lewat CLI.
 *   php spark chatai:update --check        cek & kirim notifikasi (untuk cron)
 *   php spark chatai:update                tampilkan status dan daftar perubahan
 *   php spark chatai:update --yes          pasang versi terbaru (backup DB + snapshot + migrasi)
 *   php spark chatai:update --rollback <snapshot_id>
 *   php spark chatai:update --mark <sha>   tandai versi terpasang (instalasi manual)
 */
class Update extends BaseCommand
{
    protected $group = 'ChatAI';
    protected $name = 'chatai:update';
    protected $description = 'Cek & pasang pembaruan aplikasi dari GitHub.';
    protected $usage = 'chatai:update [--check] [--yes] [--rollback <id>] [--mark <sha>]';
    protected $options = ['--check' => 'Hanya cek (dan kirim notifikasi alert bila ada versi baru).', '--yes' => 'Pasang pembaruan tanpa bertanya.',
        '--rollback' => 'Kembalikan file ke snapshot.', '--mark' => 'Tandai commit yang sedang terpasang.'];

    public function run(array $params)
    {
        try {
            if (($id = CLI::getOption('rollback')) !== null) {
                $r = Updater::rollback((string) $id, null);
                CLI::write('File dikembalikan ke ' . substr((string) $r['sha'], 0, 7) . '.', 'green');

                return EXIT_SUCCESS;
            }
            if (($sha = CLI::getOption('mark')) !== null) {
                Updater::markInstalled(strtolower((string) $sha), null);
                CLI::write('Versi terpasang ditandai ' . substr((string) $sha, 0, 7) . '.', 'green');

                return EXIT_SUCCESS;
            }
            $check = Updater::check();
            $installed = Updater::installedSha();
            CLI::write('Repo      : ' . Updater::config()['repo'] . ' (' . Updater::config()['branch'] . ', mode ' . Updater::method() . ')');
            CLI::write('Terpasang : ' . ($installed ? substr($installed, 0, 7) : 'belum diketahui'));
            CLI::write('Terbaru   : ' . substr($check['latest']['sha'], 0, 7) . ' — ' . $check['latest']['title']);
            if ($installed === $check['latest']['sha']) {
                CLI::write('Aplikasi sudah versi terbaru.', 'green');

                return EXIT_SUCCESS;
            }
            CLI::write(($check['behind'] ? $check['behind'] . ' commit baru' : 'Pembaruan tersedia') . ':', 'yellow');
            foreach (array_slice($check['commits'], 0, 15) as $c) {
                CLI::write('  ' . substr($c['sha'], 0, 7) . '  ' . $c['title']);
            }
            if (CLI::getOption('check')) {
                return EXIT_SUCCESS;
            }
            if (! CLI::getOption('yes') && CLI::prompt('Pasang sekarang?', ['n', 'y']) !== 'y') {
                return EXIT_SUCCESS;
            }
            $job = Updater::prepare(null, 'cli');
            $result = $job();
            if ($result['status'] !== 'succeeded') {
                CLI::error('Pembaruan ' . ($result['status'] === 'rolled_back' ? 'dibatalkan dan dikembalikan' : 'gagal') . ': ' . $result['error']);

                return EXIT_ERROR;
            }
            CLI::write('Pembaruan selesai: ' . substr($result['to'], 0, 7) . '.', 'green');

            return EXIT_SUCCESS;
        } catch (\Throwable $e) {
            CLI::error($e->getMessage());

            return EXIT_ERROR;
        }
    }
}
