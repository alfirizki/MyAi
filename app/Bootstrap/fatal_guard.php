<?php

/**
 * Penjaga fatal error untuk request API (?action=…), dimuat dari public/index.php SEBELUM framework.
 *
 * Fungsi shutdown dijalankan berurutan sesuai pendaftaran, jadi penjaga ini jalan lebih dulu daripada penangan
 * CodeIgniter. Setelah "Allowed memory size exhausted", penangan framework (log + backtrace + render) bisa kehabisan
 * memori lagi dan server hanya mengirim halaman 500 HTML ("Respons server bukan JSON"). Penjaga ini tanpa dependensi:
 * menaikkan batas memori, menulis satu baris log, mengirim JSON {error, correlation_id}, lalu exit.
 */
if (PHP_SAPI !== 'cli' && isset($_GET['action'])) {
    @ini_set('display_errors', '0'); // jangan cetak HTML error sebelum JSON (detail tetap masuk log)
    $GLOBALS['__chatai_fatal_reserve'] = str_repeat(' ', 1024 * 1024); // cadangan 1 MB, dilepas saat fatal
    register_shutdown_function(static function (): void {
        $e = error_get_last();
        if ($e === null || ! in_array($e['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE], true)) {
            return;
        }
        unset($GLOBALS['__chatai_fatal_reserve']);
        @ini_set('memory_limit', '-1');
        $cid = bin2hex(random_bytes(16));
        $msg = (string) $e['message'];
        $file = (string) $e['file'];
        $root = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
        if (str_starts_with($file, $root)) {
            $file = substr($file, strlen($root));
        }
        $action = preg_replace('/[^a-z0-9_]/i', '', (string) $_GET['action']);
        @file_put_contents($root . 'writable/logs/log-' . gmdate('Y-m-d') . '.log',
            'CRITICAL - ' . gmdate('Y-m-d H:i:s') . " --> [api-fatal] {$cid} {$action}: " . strtok($msg, "\n") . " @ {$file}:{$e['line']}\n",
            FILE_APPEND | LOCK_EX);
        if (preg_match('/Allowed memory size of (\d+) bytes/', $msg, $m)) {
            $text = 'Server kehabisan memori saat memproses permintaan (batas PHP ' . round((int) $m[1] / 1048576) . ' MB). '
                . 'Naikkan memory_limit PHP atau chatai.heavyMemoryLimit di .env, atau coba file yang lebih kecil.';
        } elseif (stripos($msg, 'Maximum execution time') !== false) {
            $text = 'Permintaan melewati batas waktu server. Coba lagi atau pakai file yang lebih kecil.';
        } else {
            $text = 'Terjadi kesalahan fatal pada server (' . mb_substr(strtok($msg, "\n"), 0, 160) . ').';
        }
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        if (! headers_sent()) {
            header_remove();
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo json_encode(['error' => $text . ' Kode referensi: ' . $cid, 'correlation_id' => $cid], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit(1); // hentikan fungsi shutdown berikutnya (penangan framework)
    });
}
