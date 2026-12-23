<?php

namespace App\Libraries;

use CodeIgniter\Debug\BaseExceptionHandler;
use CodeIgniter\Debug\ExceptionHandlerInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

/**
 * Error yang lolos dari Dispatcher (mis. fatal "Allowed memory size exhausted" atau batas waktu) pada request API
 * (`?action=…`) dijawab dalam format API biasa: {error, correlation_id}, dengan pesan yang bisa dipahami admin,
 * bukan JSON bawaan framework tanpa kolom `error` (yang di frontend hanya tampil "Terjadi kesalahan (HTTP 500)").
 */
final class ApiFatalHandler extends BaseExceptionHandler implements ExceptionHandlerInterface
{
    public function handle(Throwable $exception, RequestInterface $request, ResponseInterface $response, int $statusCode, int $exitCode): void
    {
        $cid = bin2hex(random_bytes(16));
        $msg = $exception->getMessage();
        log_message('critical', '[api-fatal] {cid} {action}: {msg} @ {file}:{line}', ['cid' => $cid, 'action' => (string) ($_GET['action'] ?? ''),
            'msg' => $msg, 'file' => $exception->getFile(), 'line' => $exception->getLine()]);
        if (preg_match('/Allowed memory size of (\d+) bytes/', $msg, $m)) {
            $text = 'Server kehabisan memori saat memproses permintaan (batas PHP ' . round((int) $m[1] / 1048576) . ' MB). '
                . 'Naikkan memory_limit PHP (mis. 512M) atau coba file yang lebih kecil. Kode referensi: ' . $cid;
        } elseif (preg_match('/Maximum execution time/i', $msg)) {
            $text = 'Permintaan melewati batas waktu server. Coba lagi atau pakai file yang lebih kecil. Kode referensi: ' . $cid;
        } else {
            $text = 'Terjadi kesalahan pada server. Kode referensi: ' . $cid;
        }
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        if (! headers_sent()) {
            http_response_code($statusCode >= 400 ? $statusCode : 500);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo json_encode(['error' => $text, 'correlation_id' => $cid], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit($exitCode);
    }
}
