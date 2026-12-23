<?php

namespace App\Filters;

use App\Libraries\AutoUpgrade as Upgrade;
use App\Libraries\Ops;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Pada request pertama setelah file aplikasi berubah (mis. `git pull`/salin zip manual, di luar updater Dashboard),
 * jalankan otomatis migrasi + seeder + bersihkan cache. Request berikutnya hanya membaca satu file penanda.
 * Tidak pernah memutus request: kegagalan dicatat di log dan Dashboard → Audit & operasi.
 */
class AutoUpgrade implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if (is_cli() || ! Upgrade::enabled() || ! Upgrade::needed()) {
            return null;
        }
        try {
            // Updater sedang menyalin file (mode pemeliharaan): biarkan updater yang menjalankan langkahnya.
            if (Ops::maintenance() || ! db_connect()->tableExists('migrations')) {
                return null; // instalasi baru dipasang lewat panduan instalasi, bukan otomatis
            }
            Upgrade::run(false, true, 'web');
        } catch (\Throwable $e) {
            log_message('error', '[upgrade] filter: ' . $e->getMessage());
        }

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
