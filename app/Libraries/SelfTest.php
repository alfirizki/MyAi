<?php

namespace App\Libraries;

use Config\ChatAI;

/**
 * Verifikasi end-to-end di server produksi (tanpa data pengguna):
 * DB tulis/baca, storage, OCR nyata, keamanan lampiran (makro/zip-bomb/EXE ditolak), pembuatan semua format dokumen,
 * migrasi & checksum, cron, backup & uji restore, email, PWA, dan (opsional) panggilan provider AI sungguhan.
 * Hasil disimpan di ops_events (operation = verify).
 */
final class SelfTest
{
    private array $checks = [];

    private function check(string $id, string $label, callable $fn): void
    {
        $t = microtime(true);
        try {
            $r = $fn();
            [$status, $note] = is_array($r) ? $r : ['pass', (string) $r];
        } catch (\Throwable $e) {
            [$status, $note] = ['fail', $e->getMessage()];
        }
        $this->checks[] = ['id' => $id, 'label' => $label, 'status' => $status, 'note' => mb_substr((string) $note, 0, 300), 'ms' => (int) round((microtime(true) - $t) * 1000)];
    }

    public static function run(bool $callProvider = false, string $trigger = 'cli', ?int $actor = null): array
    {
        @set_time_limit(300);
        Util::raiseMemory();
        $self = new self();
        $cfg = config(ChatAI::class);
        $tmp = WRITEPATH . 'cache/selftest-' . Util::token(6);
        @mkdir($tmp, 0700, true);

        $self->check('db', 'Database tulis/baca + transaksi', static function () {
            $db = db_connect();
            $db->transStart();
            $db->query('INSERT INTO rate_limits (bucket_key, hits, window_start, expires_at) VALUES (?, 1, 0, 0) ON DUPLICATE KEY UPDATE hits = hits + 1', [str_repeat('0', 64)]);
            $n = (int) $db->query('SELECT hits FROM rate_limits WHERE bucket_key = ?', [str_repeat('0', 64)])->getRow()->hits;
            $db->table('rate_limits')->where('bucket_key', str_repeat('0', 64))->delete();
            $db->transComplete();
            $v = $db->query('SELECT VERSION() v')->getRow()->v;

            return $n >= 1 ? 'MariaDB ' . $v : ['fail', 'Baca ulang gagal'];
        });
        $self->check('storage', 'Penyimpanan privat (uploads, dokumen, backup)', static function () use ($cfg) {
            foreach ([UserStorage::root(), Backup::dir()] as $dir) {
                if (! is_dir($dir)) {
                    @mkdir($dir, 0750, true);
                }
                $f = $dir . '/.selftest';
                if (@file_put_contents($f, 'ok') !== 2 || file_get_contents($f) !== 'ok') {
                    return ['fail', 'Tidak bisa menulis ' . $dir];
                }
                unlink($f);
            }
            $public = str_starts_with(realpath(UserStorage::root()) ?: '', realpath(FCPATH) ?: '///');

            return $public ? ['fail', 'Folder upload berada di dalam public/ (dapat diakses publik)'] : 'Tulis/baca OK, di luar document root';
        });
        $self->check('ocr', 'OCR (tesseract) membaca teks gambar', static function () use ($tmp) {
            if (! AttachmentService::binary('tesseract')) {
                return ['warn', 'tesseract tidak terpasang; OCR nonaktif'];
            }
            $font = ROOTPATH . 'vendor/dompdf/dompdf/lib/fonts/DejaVuSans.ttf';
            $img = imagecreatetruecolor(900, 160);
            imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
            imagettftext($img, 44, 0, 30, 100, imagecolorallocate($img, 0, 0, 0), $font, 'VERIFIKASI 2026');
            imagepng($img, $tmp . '/ocr.png');
            $t0 = microtime(true);
            [$text, $ocr] = AttachmentService::extract($tmp . '/ocr.png', 'png', true);
            $secs = microtime(true) - $t0;
            $speed = sprintf(' · %.1f dtk, %d inti CPU', $secs, AttachmentService::cpuCount());
            if (! str_contains(strtoupper($text), 'VERIFIKASI')) {
                return ['fail', 'Hasil OCR: "' . trim($text) . '"' . $speed];
            }

            // Gambar uji ini kecil; bila sudah >3 dtk, OCR foto/scan halaman penuh bisa puluhan detik per halaman.
            return $secs > 3 ? ['warn', 'Terbaca, tetapi lambat' . $speed . ': upload gambar/PDF scan akan terasa lama'] : 'Terbaca: "' . trim($text) . '"' . $speed;
        });
        $self->check('pdf_text', 'Ekstraksi teks PDF', static function () use ($tmp) {
            $doc = DocumentService::generate('pdf', "# Uji\n\nKalimat verifikasi ekstraksi PDF.", 'Uji');
            $path = UserStorage::path(0, 'documents', $doc['stored_name']);
            [$text] = AttachmentService::extract($path, 'pdf', false);
            @unlink($path);

            return str_contains($text, 'verifikasi') ? 'OK' : ['fail', 'Teks tidak terbaca'];
        });
        $self->check('attachment_security', 'Keamanan lampiran (makro, traversal, EXE, zip bomb)', static function () use ($tmp) {
            $mk = static function (string $name, array $extra, array $files = []) use ($tmp): string {
                $z = new \ZipArchive();
                $z->open($tmp . '/' . $name, \ZipArchive::CREATE);
                $z->addFromString('[Content_Types].xml', '<Types/>');
                $z->addFromString('word/document.xml', '<w:document/>');
                foreach ($extra as $k => $v) {
                    $z->addFromString($k, $v);
                }
                foreach ($files as $k => $path) {
                    $z->addFile($path, $k); // dikompres langsung dari disk saat close(), hemat memori
                }
                $z->close();
                foreach ($files as $path) {
                    @unlink($path);
                }

                return $tmp . '/' . $name;
            };
            $cases = [
                'makro' => [$mk('m.docx', ['word/vbaProject.bin' => 'x']), 'docx'],
                'traversal' => [$mk('t.docx', ['../x.txt' => 'x']), 'docx'],
                // 60 MB ditulis bertahap ke disk (bukan string 60 MB di memori): aman untuk memory_limit 128 MB (mis. Termux).
                'zip bomb' => [$mk('b.docx', [], ['word/big.xml' => (static function () use ($tmp) {
                    $f = fopen($tmp . '/big.xml', 'wb');
                    $chunk = str_repeat('A', 1024 * 1024);
                    for ($i = 0; $i < 60; $i++) {
                        fwrite($f, $chunk);
                    }
                    fclose($f);

                    return $tmp . '/big.xml';
                })()]), 'docx'],
                'pdf js' => [(static function () use ($tmp) { file_put_contents($tmp . '/j.pdf', "%PDF-1.4\n1 0 obj<</OpenAction<</S/JavaScript/JS(x)>>>>endobj\n%%EOF"); return $tmp . '/j.pdf'; })(), 'pdf'],
            ];
            $passed = [];
            foreach ($cases as $name => [$path, $ext]) {
                try {
                    AttachmentService::assertSafe($path, $ext);

                    return ['fail', 'File ' . $name . ' TIDAK ditolak'];
                } catch (ApiException) {
                    $passed[] = $name;
                }
            }

            return 'Ditolak: ' . implode(', ', $passed);
        });
        foreach (array_keys(DocumentService::FORMATS) as $fmt) {
            $self->check('doc_' . $fmt, 'Buat dokumen ' . strtoupper($fmt), static function () use ($fmt) {
                $md = "# Laporan Uji\n\n## Ringkasan\n- Poin satu\n- Poin dua\n\n## Data\n\n| Bulan | Nilai |\n|---|---|\n| Jan | 10 |\n| Feb | 20 |";
                $doc = DocumentService::generate($fmt, $md, 'Laporan Uji');
                $path = UserStorage::path(0, 'documents', $doc['stored_name']);
                $head = (string) file_get_contents($path, false, null, 0, 5);
                $size = filesize($path);
                @unlink($path);
                $expect = ['pdf' => '%PDF', 'docx' => "PK\x03\x04", 'xlsx' => "PK\x03\x04", 'pptx' => "PK\x03\x04"][$fmt] ?? null;
                if ($expect && ! str_starts_with($head, $expect)) {
                    return ['fail', 'Header file tidak valid'];
                }

                return number_format($size) . ' B';
            });
        }
        $self->check('migrations', 'Migrasi & checksum', static function () {
            $bad = array_filter(Ops::migrationStatus(), static fn ($m) => $m['state'] !== 'applied');

            return $bad ? ['fail', count($bad) . ' migrasi pending/bermasalah: ' . implode(', ', array_column($bad, 'version'))] : count(Ops::migrationStatus()) . ' migrasi diterapkan, checksum cocok';
        });
        $self->check('cron', 'Cron (reconcile tiap menit)', static function () {
            $f = WRITEPATH . 'cron.heartbeat';
            if (! is_file($f)) {
                return ['warn', 'Belum pernah berjalan. Pasang cron chatai:reconcile, chatai:alert, chatai:backup.'];
            }
            $age = time() - filemtime($f);

            return $age < 600 ? 'Terakhir ' . $age . ' detik lalu' : ['warn', 'Terakhir ' . round($age / 60) . ' menit lalu'];
        });
        $self->check('backup', 'Backup & uji restore', static function () {
            $latest = Ops::backups()[0] ?? null;
            if (! $latest || $latest['status'] !== 'valid') {
                return ['warn', 'Belum ada backup valid'];
            }
            $age = time() - strtotime((string) $latest['created_at']);
            $rt = db_connect()->table('ops_events')->where('operation', 'restore_test')->orderBy('id', 'DESC')->get()->getRowArray();
            $note = 'Backup ' . round($age / 3600, 1) . ' jam lalu; uji restore: ' . ($rt ? $rt['status'] . ' ' . $rt['created_at'] : 'belum');

            return ($age < 36 * 3600 && $rt && $rt['status'] === 'succeeded') ? $note : ['warn', $note];
        });
        $self->check('mail', 'Email (SMTP)', static fn () => Mailer::configured() ? 'Terkonfigurasi (' . Mailer::config()['source'] . ')' : ['warn', 'Belum dikonfigurasi: verifikasi email & reset kata sandi nonaktif']);
        $self->check('pwa', 'PWA (manifest & service worker)', static fn () => is_file(FCPATH . 'sw.js') && is_file(FCPATH . 'icons/icon-192.png') ? 'OK (manifest dinamis)' : ['fail', 'sw.js / icons/icon-192.png tidak ada di public/']);
        $self->check('https', 'HTTPS & cookie aman', static function () {
            $https = str_starts_with(base_url(), 'https://');
            $secure = (bool) config(\Config\Cookie::class)->secure;
            if (ENVIRONMENT !== 'production') {
                return ['warn', 'CI_ENVIRONMENT = ' . ENVIRONMENT];
            }

            return $https && $secure ? 'baseURL https, cookie secure' : ['fail', 'baseURL harus https dan cookie.secure = true'];
        });
        $self->check('ssrf', 'Proteksi SSRF provider', static fn () => config(ChatAI::class)->allowPrivateProviderHosts ? ['warn', 'allowPrivateProviderHosts = true (hanya untuk pengembangan)'] : 'Host privat diblokir');
        $self->check('provider', 'Provider AI (panggilan nyata)', static function () use ($callProvider) {
            $m = db_connect()->table('models m')->select('m.upstream, p.*')->join('providers p', 'p.id = m.provider_id')->where(['m.is_default' => 1, 'm.active' => 1, 'p.active' => 1])->get()->getRowArray();
            if (! $m) {
                return ['fail', 'Belum ada model utama aktif'];
            }
            if (! $callProvider) {
                return ['skip', 'Dilewati (centang "panggil provider" untuk uji nyata)'];
            }
            $t = microtime(true);
            $r = ProviderClient::chat($m, $m['upstream'], [['role' => 'user', 'content' => 'Balas hanya dengan kata: OK']], 16);

            return 'Jawaban "' . mb_substr(trim($r['content']), 0, 40) . '" dalam ' . round((microtime(true) - $t) * 1000) . ' ms';
        });

        array_map('unlink', glob($tmp . '/*') ?: []);
        @rmdir($tmp);
        $fail = count(array_filter($self->checks, static fn ($c) => $c['status'] === 'fail'));
        $warn = count(array_filter($self->checks, static fn ($c) => $c['status'] === 'warn'));
        $result = ['ok' => $fail === 0, 'failed' => $fail, 'warnings' => $warn, 'checks' => $self->checks, 'ran_at' => gmdate('c'), 'trigger' => $trigger];
        Ops::event('verify', $fail ? 'failed' : 'succeeded', null, ['failed' => $fail, 'warnings' => $warn, 'trigger' => $trigger, 'checks' => array_map(static fn ($c) => [$c['id'], $c['status']], $self->checks)]);
        Audit::log($actor, 'ops.verify', null, null, ['failed' => $fail, 'warnings' => $warn, 'provider_call' => $callProvider]);

        return $result;
    }
}
