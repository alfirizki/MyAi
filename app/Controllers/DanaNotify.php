<?php

namespace App\Controllers;

use App\Libraries\ApiException;
use App\Libraries\Dana;
use App\Libraries\DanaPayment;
use App\Libraries\Settings;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Finish Notify dari DANA (POST /v1.0/debit/notify).
 * Tanda tangan X-SIGNATURE diverifikasi dengan kunci publik DANA; tanpa sesi/CSRF.
 * Balasan sukses wajib {"responseCode":"2005600","responseMessage":"Successful"} agar DANA tidak mengirim ulang.
 */
class DanaNotify extends BaseController
{
    public function index(): ResponseInterface
    {
        $reply = fn (int $status, string $code, string $message) => $this->response->setStatusCode($status)
            ->setJSON(['responseCode' => $code, 'responseMessage' => $message]);
        if (! Dana::configured() || trim((string) Settings::get('billing.dana_public_key')) === '') {
            return $reply(503, '5035600', 'Service Unavailable');
        }
        $raw = (string) $this->request->getBody();
        if ($raw === '' || strlen($raw) > 64 * 1024) {
            return $reply(400, '4005600', 'Bad Request');
        }
        $ts = $this->request->getHeaderLine('X-TIMESTAMP');
        $sig = $this->request->getHeaderLine('X-SIGNATURE');
        // Path yang ditandatangani DANA = path URL notifikasi; dukung instalasi di subfolder.
        $paths = array_unique(array_filter([Dana::PATH_NOTIFY, (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), (string) parse_url(Dana::notifyUrl(), PHP_URL_PATH)]));
        $ok = false;
        foreach ($paths as $path) {
            if (Dana::verify('POST', $path, $raw, $ts, $sig)) {
                $ok = true;
                break;
            }
        }
        if (! $ok) {
            log_message('warning', '[dana] notify dengan tanda tangan tidak valid ditolak.');

            return $reply(401, '4015600', 'Unauthorized. Invalid Signature');
        }
        $body = json_decode($raw, true);
        if (! is_array($body)) {
            return $reply(400, '4005600', 'Bad Request');
        }
        try {
            $status = DanaPayment::notify($body);
            log_message('info', '[dana] notify {ref}: {s}', ['ref' => mb_substr((string) ($body['originalPartnerReferenceNo'] ?? ''), 0, 40), 's' => $status]);

            return $reply(200, '2005600', 'Successful');
        } catch (ApiException $e) {
            log_message('warning', '[dana] notify ditolak: {e}', ['e' => $e->getMessage()]);

            return $e->getCode() === 404 ? $reply(404, '4045601', 'Transaction Not Found') : $reply(400, '4005601', 'Invalid Field Format');
        } catch (\Throwable $e) {
            log_message('error', '[dana] notify gagal: {e}', ['e' => $e->getMessage()]);

            return $reply(500, '5005600', 'General Error');
        }
    }
}
