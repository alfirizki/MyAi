<?php

namespace App\Controllers;

use App\Libraries\Auth;
use CodeIgniter\HTTP\ResponseInterface;
use Config\ChatAI;

/**
 * Pratinjau dokumen HTML hasil skill UI Frontend di iframe.
 * Aman: CSP `sandbox` (origin opaque: tidak bisa membaca cookie/sesi atau memanggil API), tanpa koneksi keluar,
 * hanya boleh di-frame oleh aplikasi sendiri, dan hanya untuk pemilik dokumen.
 */
class Preview extends BaseController
{
    public function doc(string $messageId = '0'): ResponseInterface
    {
        $user = Auth::user();
        $doc = $user ? db_connect()->table('generated_documents d')->select('d.*')
            ->join('messages m', 'm.id = d.message_id')->join('conversations c', 'c.id = m.conversation_id')
            ->where('d.message_id', (int) $messageId)->where('c.user_id', $user['id'])->get()->getRowArray() : null;
        $path = $doc ? \App\Libraries\UserStorage::path((int) $doc['user_id'], 'documents', $doc['stored_name']) : null;
        if (! $doc || ! str_starts_with($doc['mime'], 'text/html') || ! is_file($path)) {
            return $this->response->setStatusCode(404)->setContentType('text/plain')->setBody('Tidak ditemukan.');
        }

        return $this->response
            ->setHeader('Content-Type', 'text/html; charset=utf-8')
            ->setHeader('Content-Security-Policy', "sandbox allow-scripts allow-popups allow-forms allow-modals; default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline' https:; img-src data: blob: https:; font-src data: https:; media-src data: https:; form-action 'none'; frame-ancestors 'self'")
            ->setHeader('X-Frame-Options', 'SAMEORIGIN')
            ->setHeader('Cache-Control', 'private, no-store')
            ->setHeader('Referrer-Policy', 'no-referrer')
            ->setBody((string) file_get_contents($path));
    }
}
