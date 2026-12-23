<?php

namespace App\Libraries;

use CodeIgniter\HTTP\Files\UploadedFile;
use Config\ChatAI;
use PhpOffice\PhpSpreadsheet\IOFactory as SpreadsheetIO;
use ZipArchive;

/**
 * Upload lampiran privat:
 *  - whitelist ekstensi + pencocokan MIME (finfo) + magic bytes,
 *  - deteksi executable, zip bomb, path traversal, makro (vbaProject/OLE VBA), OLE berbahaya,
 *  - PDF dengan aksi /Launch, /JavaScript, /EmbeddedFile ditolak,
 *  - gambar: cek dimensi (decompression bomb),
 *  - ekstraksi teks + OCR (Tesseract ind+eng) untuk gambar & PDF hasil scan.
 * File disimpan di WRITEPATH (di luar web root) dengan nama acak.
 */
final class AttachmentService
{
    private const MIME_MAP = [
        'pdf'  => ['application/pdf'],
        'doc'  => ['application/msword', 'application/x-ole-storage', 'application/CDFV2', 'application/vnd.ms-office', 'application/octet-stream'],
        'xls'  => ['application/vnd.ms-excel', 'application/x-ole-storage', 'application/CDFV2', 'application/vnd.ms-office', 'application/octet-stream'],
        'ppt'  => ['application/vnd.ms-powerpoint', 'application/x-ole-storage', 'application/CDFV2', 'application/vnd.ms-office', 'application/octet-stream'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream'],
        'jpg'  => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'], 'gif' => ['image/gif'],
        'webp' => ['image/webp'], 'bmp' => ['image/bmp', 'image/x-ms-bmp'], 'avif' => ['image/avif', 'application/octet-stream'],
    ];
    /** Teks biasa: hanya untuk basis pengetahuan proyek. */
    public const TEXT_EXT = ['txt' => ['text/plain'], 'md' => ['text/plain', 'text/markdown', 'text/x-markdown'], 'csv' => ['text/plain', 'text/csv', 'application/csv']];
    private const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'avif'];
    private const OOXML_MAIN = ['docx' => 'word/document.xml', 'xlsx' => 'xl/workbook.xml', 'pptx' => 'ppt/presentation.xml'];

    public static function store(array $user, int $workspaceId, UploadedFile $file): array
    {
        [$original, $ext, $size] = self::precheck($file);
        Util::raiseMemory(); // ekstraksi Excel/PDF/OCR bisa melewati 128 MB
        @set_time_limit(300); // OCR/ekstraksi di perangkat lambat (mis. HP) bisa lebih dari 30 detik

        // Entitlement paket: jumlah & total byte lampiran bulan ini.
        Period::touch($workspaceId); // siklus Free dimulai pada pemakaian pertama
        [, $start, $end] = Period::workspace($workspaceId);
        $db = db_connect();
        $month = $db->table('attachments a')->select('COUNT(*) AS n, COALESCE(SUM(a.size),0) AS bytes, COALESCE(SUM(a.ocr_used),0) AS ocr')
            ->join('workspace_members m', 'm.user_id = a.user_id AND m.workspace_id = ' . (int) $workspaceId)
            ->where('a.created_at >=', $start)->where('a.created_at <', $end)->get()->getRowArray();
        Entitlements::assert($workspaceId, 'attachments', (int) $month['n'], 1, 'Lampiran');
        Entitlements::assert($workspaceId, 'attachment_bytes', (int) $month['bytes'], $size, 'Ukuran lampiran');

        $mime = self::verifyContent($file, $ext);
        StorageQuota::assert((int) $user['id'], $workspaceId, $size, 'Lampiran');

        $dir = UserStorage::dir((int) $user['id'], 'attachments');
        $stored = Util::token(20) . '.' . $ext;
        $file->move($dir, $stored);
        $path = $dir . DIRECTORY_SEPARATOR . $stored;
        chmod($path, 0640);

        $kind = in_array($ext, self::IMAGE_EXT, true) ? 'image' : 'document';
        $ocrAllowed = Entitlements::feature($workspaceId, 'ocr');
        $ocrAllowed = $ocrAllowed['enabled'] && ($ocrAllowed['limit'] === null || (int) $month['ocr'] < $ocrAllowed['limit']);
        // OCR (gambar & PDF hasil scan) lambat di server kecil: dikerjakan proses latar belakang agar upload langsung
        // selesai. Teks biasa (PDF teks, Office) tetap diekstrak langsung karena cepat.
        $background = self::backgroundAvailable();
        try {
            [$text, $ocrUsed, $deferred] = self::extract($path, $ext, $ocrAllowed, $background);
        } catch (\Throwable $e) {
            log_message('warning', '[attachment] ekstraksi gagal {name}: {err}', ['name' => $original, 'err' => $e->getMessage()]);
            [$text, $ocrUsed, $deferred] = ['', false, false];
        }

        $publicId = Util::token(16);
        $db->table('attachments')->insert([
            'public_id' => $publicId, 'user_id' => $user['id'], 'original_name' => $original, 'stored_name' => $stored,
            'extension' => $ext, 'mime' => $mime, 'size' => $size, 'kind' => $kind,
            'extracted_text' => $text !== '' ? mb_substr($text, 0, 2_000_000) : null, 'ocr_used' => $ocrUsed ? 1 : 0, 'created_at' => Util::now(),
            'extract_status' => $deferred ? 'pending' : 'done', 'extract_ocr' => $ocrAllowed ? 1 : 0, 'extract_started_at' => $deferred ? Util::now() : null,
        ]);
        if ($deferred && ! self::spawnWorker($publicId)) {
            // Proses latar belakang gagal dijalankan: kerjakan sekarang (perilaku lama).
            self::completeExtraction($publicId);

            return self::summary($publicId);
        }

        return ['id' => $publicId, 'name' => $original, 'size' => $size, 'kind' => $kind,
            'text_extracted' => $deferred ? null : $text !== '', 'ocr' => $ocrUsed, 'processing' => $deferred];
    }

    /* ------------------------------------------------------------ OCR latar belakang */

    /** Ringkasan lampiran untuk frontend (dipakai juga oleh attachment_status). */
    public static function summary(string $publicId): array
    {
        $r = db_connect()->table('attachments')->where('public_id', $publicId)->get()->getRowArray();
        if (! $r) {
            return [];
        }
        $processing = in_array($r['extract_status'] ?? 'done', ['pending', 'running'], true);

        return ['id' => $r['public_id'], 'name' => $r['original_name'], 'size' => (int) $r['size'], 'kind' => $r['kind'],
            'text_extracted' => $processing ? null : (string) $r['extracted_text'] !== '', 'ocr' => (bool) $r['ocr_used'], 'processing' => $processing];
    }

    public static function backgroundAvailable(): bool
    {
        return filter_var(env('chatai.backgroundExtract', true), FILTER_VALIDATE_BOOL) && function_exists('proc_open') && self::phpCli() !== null;
    }

    /** Biner PHP CLI untuk menjalankan spark (di PHP-FPM, PHP_BINARY adalah php-fpm, bukan CLI). */
    public static function phpCli(): ?string
    {
        if (in_array(PHP_SAPI, ['cli', 'cli-server'], true) && is_executable(PHP_BINARY)) {
            return PHP_BINARY;
        }
        foreach ([PHP_BINDIR . '/php', '/data/data/com.termux/files/usr/bin/php', '/usr/bin/php', '/usr/local/bin/php'] as $bin) {
            if (is_executable($bin)) {
                return $bin;
            }
        }

        return null;
    }

    /** Jalankan `spark chatai:extract <id>` terlepas dari request ini. */
    private static function spawnWorker(string $publicId): bool
    {
        $php = self::phpCli();
        if (! $php || ! preg_match('/^[a-f0-9]{32}$/', $publicId)) {
            return false;
        }
        $cmd = 'cd ' . escapeshellarg(rtrim(ROOTPATH, '/')) . ' && nohup ' . escapeshellarg($php) . ' spark chatai:extract ' . $publicId . ' >/dev/null 2>&1 &';
        $proc = @proc_open(['sh', '-c', $cmd], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (! is_resource($proc)) {
            return false;
        }

        return proc_close($proc) === 0;
    }

    /**
     * Kerjakan OCR lampiran berstatus pending (diklaim atomik agar tidak dikerjakan dua kali).
     * $force: ambil alih juga yang "running" (pekerjanya diduga mati). @return bool apakah dikerjakan oleh pemanggil ini
     */
    public static function completeExtraction(string $publicId, bool $force = false): bool
    {
        $db = db_connect();
        $q = $db->table('attachments')->where('public_id', $publicId)->whereIn('extract_status', $force ? ['pending', 'running'] : ['pending']);
        $q->update(['extract_status' => 'running', 'extract_started_at' => Util::now()]);
        if ($db->affectedRows() < 1) {
            return false;
        }
        $row = $db->table('attachments')->where('public_id', $publicId)->get()->getRowArray();
        Util::raiseMemory();
        @set_time_limit(600);
        $status = 'done';
        try {
            $path = UserStorage::path((int) $row['user_id'], 'attachments', $row['stored_name']);
            [$text, $ocrUsed] = self::extract($path, $row['extension'], (bool) $row['extract_ocr']);
            $text = $text !== '' ? $text : (string) $row['extracted_text'];
        } catch (\Throwable $e) {
            log_message('warning', '[attachment] OCR latar belakang gagal {id}: {err}', ['id' => $publicId, 'err' => $e->getMessage()]);
            [$text, $ocrUsed, $status] = [(string) $row['extracted_text'], false, 'failed'];
        }
        $db->table('attachments')->where('id', $row['id'])->update([
            'extracted_text' => $text !== '' ? mb_substr($text, 0, 2_000_000) : null, 'ocr_used' => $ocrUsed ? 1 : 0, 'extract_status' => $status,
        ]);

        return true;
    }

    /**
     * Tunggu OCR latar belakang lampiran yang akan dikirim ke AI. Yang belum diambil pekerja dikerjakan langsung; pekerja
     * yang macet (>5 menit) diambil alih. @return array baris lampiran terbaru (urutan sama)
     */
    public static function awaitExtraction(array $attachments, ?callable $emit = null, int $timeout = 300): array
    {
        $ids = array_column(array_filter($attachments, static fn ($a) => in_array($a['extract_status'] ?? 'done', ['pending', 'running'], true)), 'public_id');
        if (! $ids) {
            return $attachments;
        }
        if ($emit) {
            $emit('status', 'Membaca teks lampiran (OCR)…');
        }
        @set_time_limit(0);
        $db = db_connect();
        $deadline = microtime(true) + $timeout;
        $grace = microtime(true) + 3; // beri pekerja sedikit waktu untuk mengklaim
        while (true) {
            $rows = $db->table('attachments')->select('public_id, extract_status, extract_started_at')->whereIn('public_id', $ids)->get()->getResultArray();
            $open = array_filter($rows, static fn ($r) => in_array($r['extract_status'], ['pending', 'running'], true));
            if (! $open) {
                break;
            }
            foreach ($open as $r) {
                $stale = $r['extract_status'] === 'running' && strtotime($r['extract_started_at'] . ' UTC') < time() - 300;
                $waitedLong = strtotime($r['extract_started_at'] . ' UTC') < time() - 5; // pekerja seharusnya sudah mengklaim
                if (($r['extract_status'] === 'pending' && (microtime(true) > $grace || $waitedLong)) || $stale || microtime(true) > $deadline) {
                    self::completeExtraction($r['public_id'], $stale || microtime(true) > $deadline);
                }
            }
            if (microtime(true) > $deadline + 600) {
                break;
            }
            usleep(400_000);
        }
        $fresh = [];
        foreach ($db->table('attachments')->whereIn('public_id', array_column($attachments, 'public_id'))->get()->getResultArray() as $r) {
            $fresh[$r['public_id']] = $r;
        }

        return array_map(static fn ($a) => $fresh[$a['public_id']] ?? $a, $attachments);
    }

    /** Cron: selesaikan OCR yang tertinggal (pekerja gagal start atau mati). @return int jumlah dikerjakan */
    public static function reconcileStale(int $limit = 3): int
    {
        $db = db_connect();
        $rows = $db->table('attachments')->select('public_id, extract_status')
            ->groupStart()->where('extract_status', 'pending')->where('extract_started_at <', gmdate('Y-m-d H:i:s', time() - 60))->groupEnd()
            ->orGroupStart()->where('extract_status', 'running')->where('extract_started_at <', gmdate('Y-m-d H:i:s', time() - 600))->groupEnd()
            ->orderBy('id')->limit($limit)->get()->getResultArray();
        $n = 0;
        foreach ($rows as $r) {
            $n += self::completeExtraction($r['public_id'], $r['extract_status'] === 'running') ? 1 : 0;
        }

        return $n;
    }

    /**
     * Validasi nama, ekstensi, dan ukuran file unggahan. @return array{0:string, 1:string, 2:int} nama aman, ekstensi, ukuran
     */
    public static function precheck(UploadedFile $file, bool $allowText = false): array
    {
        $cfg = config(ChatAI::class);
        if (! $file->isValid()) {
            throw new ApiException('Upload gagal: ' . $file->getErrorString(), 422);
        }
        $original = self::safeName($file->getClientName());
        $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        if (! in_array($ext, $cfg->attachmentExtensions, true) && ! ($allowText && isset(self::TEXT_EXT[$ext]))) {
            throw new ApiException('Format file tidak didukung. Gunakan PDF, Office, JPEG, PNG, GIF, WebP, BMP, atau AVIF' . ($allowText ? ', TXT, MD, CSV' : '') . '.', 422);
        }
        $size = (int) $file->getSize();
        if ($size < 1 || $size > $cfg->attachmentMaxBytes) {
            throw new ApiException('Ukuran file wajib 1 B–10 MiB.', 422);
        }

        return [$original, $ext, $size];
    }

    /** Cocokkan isi file (MIME) dengan ekstensi dan periksa keamanannya. @return string MIME */
    public static function verifyContent(UploadedFile $file, string $ext): string
    {
        $tmp = $file->getTempName();
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: 'application/octet-stream';
        if (! in_array($mime, self::MIME_MAP[$ext] ?? self::TEXT_EXT[$ext] ?? [], true)) {
            throw new ApiException('Isi file tidak sesuai dengan ekstensinya (' . $mime . ').', 422);
        }
        self::assertSafe($tmp, $ext);
        if (isset(self::TEXT_EXT[$ext]) && ! mb_check_encoding((string) file_get_contents($tmp), 'UTF-8')) {
            throw new ApiException('File teks wajib berenkode UTF-8.', 422);
        }

        return $mime;
    }

    public static function safeName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F<>:"|?*]+/u', '', $name) ?? 'file';
        $name = trim($name, " .");

        return mb_substr($name !== '' ? $name : 'file', -150);
    }

    /* ------------------------------------------------------------ security checks */

    public static function assertSafe(string $path, string $ext): void
    {
        $head = (string) file_get_contents($path, false, null, 0, 8);
        if (str_starts_with($head, 'MZ') || str_starts_with($head, "\x7FELF") || str_starts_with($head, '#!') || str_starts_with($head, "\xCA\xFE\xBA\xBE") || str_starts_with($head, "\xCF\xFA\xED\xFE")) {
            throw new ApiException('File executable tidak diizinkan.', 422);
        }
        match (true) {
            isset(self::OOXML_MAIN[$ext]) => self::assertSafeOoxml($path, $ext),
            in_array($ext, ['doc', 'xls', 'ppt'], true) => self::assertSafeOle($path),
            $ext === 'pdf' => self::assertSafePdf($path),
            in_array($ext, self::IMAGE_EXT, true) => self::assertSafeImage($path, $ext),
            default => null,
        };
    }

    private static function assertSafeOoxml(string $path, string $ext): void
    {
        $cfg = config(ChatAI::class);
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new ApiException('Dokumen Office rusak atau bukan arsip OOXML yang valid.', 422);
        }
        try {
            if ($zip->numFiles > $cfg->zipMaxEntries) {
                throw new ApiException('Dokumen memuat terlalu banyak entri (dugaan zip bomb).', 422);
            }
            $total = 0;
            $compressed = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = $stat['name'];
                if (str_contains($name, '..') || str_starts_with($name, '/') || str_contains($name, '\\') || preg_match('/^[A-Za-z]:/', $name)) {
                    throw new ApiException('Dokumen memuat path berbahaya (path traversal).', 422);
                }
                if (preg_match('/vbaProject\.bin$|vbaData\.xml$|\.(exe|dll|com|bat|cmd|scr|js|vbs|ps1|jar|msi|hta)$/i', $name)) {
                    throw new ApiException('Dokumen berisi makro atau file executable dan ditolak.', 422);
                }
                if (preg_match('#(^|/)embeddings/.*\.(bin|exe)$#i', $name) || preg_match('#activeX#i', $name)) {
                    throw new ApiException('Dokumen berisi objek OLE/ActiveX tertanam dan ditolak.', 422);
                }
                $total += $stat['size'];
                $compressed += $stat['comp_size'];
                if ($stat['comp_size'] > 0 && $stat['size'] / $stat['comp_size'] > $cfg->zipMaxRatio && $stat['size'] > 1_000_000) {
                    throw new ApiException('Rasio kompresi tidak wajar (dugaan zip bomb).', 422);
                }
            }
            if ($total > $cfg->zipMaxUncompressedBytes) {
                throw new ApiException('Ukuran dokumen setelah diekstrak terlalu besar (dugaan zip bomb).', 422);
            }
            if ($zip->locateName('[Content_Types].xml') === false || $zip->locateName(self::OOXML_MAIN[$ext]) === false) {
                throw new ApiException('Struktur dokumen tidak sesuai dengan format .' . $ext . '.', 422);
            }
            $types = (string) $zip->getFromName('[Content_Types].xml');
            if (stripos($types, 'macroEnabled') !== false || stripos($types, 'vbaProject') !== false) {
                throw new ApiException('Dokumen dengan makro (macro-enabled) tidak diizinkan.', 422);
            }
        } finally {
            $zip->close();
        }
    }

    private static function assertSafeOle(string $path): void
    {
        $data = (string) file_get_contents($path);
        if (! str_starts_with($data, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            throw new ApiException('Dokumen Office lama tidak valid (bukan OLE).', 422);
        }
        // Nama stream OLE disimpan UTF-16LE.
        $utf16 = static fn (string $s): string => mb_convert_encoding($s, 'UTF-16LE', 'UTF-8');
        foreach (['_VBA_PROJECT', 'VBA', 'Macros', 'PROJECTwm'] as $needle) {
            if (str_contains($data, $utf16($needle)) && ($needle !== 'VBA' || str_contains($data, $utf16('dir')))) {
                throw new ApiException('Dokumen berisi makro VBA dan ditolak.', 422);
            }
        }
        if (str_contains($data, $utf16("\x01Ole10Native"))) {
            throw new ApiException('Dokumen berisi objek OLE tertanam dan ditolak.', 422);
        }
    }

    private static function assertSafePdf(string $path): void
    {
        $data = (string) file_get_contents($path);
        if (! str_starts_with(ltrim(substr($data, 0, 1024)), '%PDF-')) {
            throw new ApiException('File PDF tidak valid.', 422);
        }
        if (preg_match('#/(Launch|JavaScript|JS|EmbeddedFile|RichMedia|XFA)\b#', $data)) {
            throw new ApiException('PDF berisi skrip, aksi Launch, atau file tertanam dan ditolak.', 422);
        }
    }

    private static function assertSafeImage(string $path, string $ext): void
    {
        $info = @getimagesize($path);
        if ($ext === 'avif' && $info === false) {
            $head = (string) file_get_contents($path, false, null, 4, 8);
            if (! str_starts_with($head, 'ftypavi')) {
                throw new ApiException('Gambar AVIF tidak valid.', 422);
            }

            return;
        }
        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            throw new ApiException('File gambar tidak valid.', 422);
        }
        if ($info[0] * $info[1] > config(ChatAI::class)->imageMaxPixels) {
            throw new ApiException('Dimensi gambar terlalu besar.', 422);
        }
    }

    /* ------------------------------------------------------------ extraction */

    /**
     * @param bool $deferOcr bila true, OCR tidak dijalankan; hasil ke-3 = true menandakan OCR perlu dikerjakan nanti
     * @return array{0:string,1:bool,2:bool} [teks, apakah OCR dipakai, OCR ditunda]
     */
    public static function extract(string $path, string $ext, bool $ocrAllowed, bool $deferOcr = false): array
    {
        $deferOcr = $deferOcr && $ocrAllowed && self::binary('tesseract') !== null;
        if (in_array($ext, self::IMAGE_EXT, true)) {
            if ($deferOcr) {
                return ['', false, true];
            }

            return $ocrAllowed ? [self::ocrImage($path, $ext), true, false] : ['', false, false];
        }
        $text = match ($ext) {
            'pdf'  => self::pdfText($path),
            'docx' => self::ooxmlText($path, '#^word/(document|footnotes|endnotes|header\d*|footer\d*)\.xml$#', 'w:p'),
            'pptx' => self::ooxmlText($path, '#^ppt/slides/slide\d+\.xml$#', 'a:p', true),
            'xlsx', 'xls' => self::spreadsheetText($path, $ext),
            'doc'  => self::legacyWordText($path),
            'ppt'  => self::legacyStrings($path),
            default => '',
        };
        $text = trim($text);
        if ($ext === 'pdf' && mb_strlen(preg_replace('/\s+/u', '', $text) ?? '') < 40 && $ocrAllowed) {
            if ($deferOcr && self::binary('pdftoppm')) {
                return [$text, false, true];
            }
            $ocr = self::ocrPdf($path);
            if ($ocr !== '') {
                return [$ocr, true, false];
            }
        }

        return [$text, false, false];
    }

    /** Lingkungan proses anak (Termux: pustaka sistem dari prefix Termux). @return array<string,string>|null */
    private static function childEnv(array $extra = []): ?array
    {
        $env = null;
        if (is_dir('/data/data/com.termux/files/usr/lib')) {
            $env = getenv();
            unset($env['LD_PRELOAD']);
            $env['LD_LIBRARY_PATH'] = '/data/data/com.termux/files/usr/lib';
        }

        return $extra ? array_merge($env ?? getenv(), $extra) : $env;
    }

    /** Jumlah inti CPU (untuk OCR paralel). */
    public static function cpuCount(): int
    {
        static $n = null;
        if ($n === null) {
            $info = @file_get_contents('/proc/cpuinfo');
            $n = $info ? preg_match_all('/^processor\s*:/m', $info) : 0;
            if ($n < 1 && ($bin = self::binary('nproc'))) {
                $n = (int) trim((string) self::run([$bin], 5));
            }
            $n = max(1, $n);
        }

        return $n;
    }

    /**
     * Jalankan beberapa perintah sekaligus (maks. $parallel bersamaan). Keluaran tiap perintah ditulis ke file oleh
     * perintah itu sendiri; fungsi ini hanya menunggu. Proses melewati $timeout detik dihentikan.
     */
    private static function runParallel(array $cmds, int $parallel, int $timeout, array $extraEnv = []): void
    {
        $env = self::childEnv($extraEnv);
        $queue = $cmds;
        $running = [];
        while ($queue || $running) {
            while ($queue && count($running) < $parallel) {
                $proc = proc_open(array_shift($queue), [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
                if (is_resource($proc)) {
                    $running[] = [$proc, microtime(true)];
                }
            }
            usleep(50_000);
            foreach ($running as $k => [$proc, $started]) {
                $st = proc_get_status($proc);
                if (! $st['running']) {
                    proc_close($proc);
                    unset($running[$k]);
                } elseif (microtime(true) - $started > $timeout) {
                    proc_terminate($proc, 9);
                    proc_close($proc);
                    unset($running[$k]);
                }
            }
        }
    }

    private static function run(array $cmd, int $timeout = 60): ?string
    {
        $timeoutBin = self::binary('timeout');
        $wrapped = $timeoutBin ? [$timeoutBin, (string) $timeout] : [];
        $env = self::childEnv();
        $proc = proc_open(array_merge($wrapped, $cmd), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if (! is_resource($proc)) {
            return null;
        }
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        return $code === 0 ? (string) $out : null;
    }

    public static function binary(string $name): ?string
    {
        foreach (['/data/data/com.termux/files/usr/bin/', '/usr/bin/', '/usr/local/bin/', '/opt/homebrew/bin/'] as $dir) {
            if (is_executable($dir . $name)) {
                return $dir . $name;
            }
        }

        return null;
    }

    private static function pdfText(string $path): string
    {
        if ($bin = self::binary('pdftotext')) {
            $out = self::run([$bin, '-layout', '-l', '200', $path, '-']);
            if ($out !== null) {
                return $out;
            }
        }
        try {
            return (new \Smalot\PdfParser\Parser())->parseFile($path)->getText();
        } catch (\Throwable) {
            return '';
        }
    }

    private static function ocrPdf(string $path): string
    {
        $pdftoppm = self::binary('pdftoppm');
        $tesseract = self::binary('tesseract');
        if (! $pdftoppm || ! $tesseract) {
            return '';
        }
        $dir = WRITEPATH . 'cache/ocr_' . Util::token(8);
        mkdir($dir, 0700, true);
        try {
            self::run([$pdftoppm, '-r', '200', '-gray', '-png', '-l', (string) config(ChatAI::class)->ocrMaxPages, $path, $dir . '/p'], 120);
            $pages = glob($dir . '/p*.png') ?: [];
            sort($pages, SORT_NATURAL);
            // Halaman di-OCR paralel (1 thread per proses agar tidak berebut CPU): jauh lebih cepat di HP 8 inti.
            $parallel = max(1, min(count($pages), 4, self::cpuCount() - 1));
            $cmds = array_map(static fn ($page) => [$tesseract, $page, $page, '-l', config(ChatAI::class)->ocrLanguages], $pages);
            self::runParallel($cmds, $parallel, 120, ['OMP_THREAD_LIMIT' => '1']);
            $text = [];
            foreach ($pages as $i => $page) {
                $out = @file_get_contents($page . '.txt');
                if ($out !== false && trim($out) !== '') {
                    $text[] = '--- Halaman ' . ($i + 1) . " ---\n" . trim($out);
                }
            }

            return implode("\n\n", $text);
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }

    private static function ocrImage(string $path, string $ext): string
    {
        $tesseract = self::binary('tesseract');
        if (! $tesseract) {
            return '';
        }
        $input = $path;
        $tmp = null;
        // Konversi format yang mungkin tidak didukung leptonica ke PNG via GD.
        if (in_array($ext, ['avif', 'webp', 'bmp', 'gif'], true)) {
            $img = match ($ext) {
                'avif' => function_exists('imagecreatefromavif') ? @imagecreatefromavif($path) : false,
                'webp' => @imagecreatefromwebp($path),
                'bmp'  => @imagecreatefrombmp($path),
                'gif'  => @imagecreatefromgif($path),
            };
            if ($img === false) {
                return '';
            }
            $tmp = WRITEPATH . 'cache/ocr_' . Util::token(8) . '.png';
            imagepng($img, $tmp);
            imagedestroy($img);
            $input = $tmp;
        }
        try {
            return trim((string) self::run([$tesseract, $input, '-', '-l', config(ChatAI::class)->ocrLanguages], 90));
        } finally {
            if ($tmp) {
                @unlink($tmp);
            }
        }
    }

    private static function ooxmlText(string $path, string $pattern, string $paragraphTag, bool $numberParts = false): string
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return '';
        }
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (preg_match($pattern, $name)) {
                $names[] = $name;
            }
        }
        natsort($names);
        $out = [];
        foreach (array_values($names) as $idx => $name) {
            $xml = (string) $zip->getFromName($name);
            if (strlen($xml) > 50_000_000) {
                continue;
            }
            $xml = preg_replace('#</' . preg_quote($paragraphTag, '#') . '>#', "\n", $xml) ?? $xml;
            $xml = preg_replace('#<(w:tab|w:br|a:br)\b[^>]*/>#', ' ', $xml) ?? $xml;
            $text = html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
            $text = trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text);
            if ($text !== '') {
                $out[] = ($numberParts ? '--- Slide ' . ($idx + 1) . " ---\n" : '') . $text;
            }
        }
        $zip->close();

        return implode("\n\n", $out);
    }

    private static function spreadsheetText(string $path, string $ext = 'xlsx'): string
    {
        try {
            // Pembaca dikunci sesuai ekstensi yang sudah lolos validasi (bukan ditebak dari isi file), agar file
            // tidak bisa diarahkan ke pembaca lain (ODS, Gnumeric, HTML, SpreadsheetML) yang tidak kita izinkan.
            $reader = SpreadsheetIO::createReader($ext === 'xls' ? 'Xls' : 'Xlsx');
            $reader->setReadDataOnly(true);
            // Hanya 2.000 baris × 100 kolom pertama yang dimuat: sheet dengan area sangat luas (format/sel kosong
            // sampai ribuan baris) tidak lagi menghabiskan memori PHP.
            $reader->setReadFilter(new class () implements \PhpOffice\PhpSpreadsheet\Reader\IReadFilter {
                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    return $row <= 2001 && \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($columnAddress) <= 100;
                }
            });
            $book = $reader->load($path);
            $out = [];
            foreach ($book->getWorksheetIterator() as $sheet) {
                // Tiap sheet diproses terpisah: satu sheet rusak tidak membuat seluruh file dianggap kosong.
                try {
                    $out[] = '--- Sheet: ' . $sheet->getTitle() . ' ---';
                    $lastRow = min(2000, $sheet->getHighestDataRow());
                    $lastColIdx = min(100, \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestDataColumn()));
                    $lastCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($lastColIdx);
                    // Rumus TIDAK dihitung ulang (bisa merujuk file lain/fungsi yang tidak didukung dan membuat
                    // seluruh pembacaan gagal): pakai nilai tersimpan di file, baru hitung bila tidak ada.
                    $rows = $sheet->rangeToArray('A1:' . $lastCol . $lastRow, null, false, false, true);
                    foreach ($rows as $r => $row) {
                        $cells = [];
                        foreach ($row as $col => $v) {
                            if (is_string($v) && str_starts_with($v, '=')) {
                                $cell = $sheet->getCell($col . $r);
                                $v = $cell->getOldCalculatedValue();
                                if ($v === null) {
                                    try {
                                        $v = $cell->getCalculatedValue();
                                    } catch (\Throwable) {
                                        $v = '';
                                    }
                                }
                            }
                            $cells[] = $v === null ? '' : (is_float($v) ? (string) round($v, 6) : (string) $v);
                        }
                        if (implode('', $cells) !== '') {
                            $out[] = rtrim(implode("\t", $cells), "\t");
                        }
                    }
                    if ($sheet->getHighestDataRow() > 2000) {
                        $out[] = '… (dipotong)';
                    }
                } catch (\Throwable $e) {
                    log_message('warning', '[attachment] sheet {s} gagal dibaca: {e}', ['s' => $sheet->getTitle(), 'e' => $e->getMessage()]);
                    $out[] = '(sheet ini gagal dibaca)';
                }
                $sheet->disconnectCells();
            }

            return implode("\n", $out);
        } catch (\Throwable $e) {
            log_message('error', '[attachment] spreadsheet gagal dibaca: {e}', ['e' => $e->getMessage()]);

            return '';
        }
    }

    private static function legacyWordText(string $path): string
    {
        try {
            $phpWord = \PhpOffice\PhpWord\IOFactory::load($path, 'MsDoc');
            $out = [];
            foreach ($phpWord->getSections() as $section) {
                foreach ($section->getElements() as $el) {
                    if (method_exists($el, 'getText')) {
                        $t = $el->getText();
                        $out[] = is_string($t) ? $t : '';
                    }
                }
            }
            $text = trim(implode("\n", $out));
            if ($text !== '') {
                return $text;
            }
        } catch (\Throwable) {
            // lanjut ke ekstraksi string
        }

        return self::legacyStrings($path);
    }

    /** Fallback: ambil rangkaian teks UTF-16LE/ASCII yang dapat dibaca dari biner OLE. */
    private static function legacyStrings(string $path): string
    {
        $data = (string) file_get_contents($path);
        preg_match_all('/(?:[\x20-\x7E]\x00){4,}/', $data, $wide);
        $parts = array_map(static fn ($s) => mb_convert_encoding($s, 'UTF-8', 'UTF-16LE'), $wide[0]);
        $parts = array_filter($parts, static fn ($s) => preg_match('/[a-zA-Z]{3}/', $s) && ! preg_match('/^(Microsoft|Times New Roman|Arial|Calibri|Normal|Default)/', $s));

        return implode("\n", array_unique($parts));
    }
}
