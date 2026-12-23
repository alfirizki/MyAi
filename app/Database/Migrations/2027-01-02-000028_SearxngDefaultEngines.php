<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 1.30.2: engine SearXNG bawaan aplikasi ("google,bing,duckduckgo") sering diblokir di IP server dan hasilnya tidak nyambung.
 * Bila admin belum mengubahnya, kosongkan agar memakai engine bawaan instance (sama seperti saat dibuka di browser).
 */
class SearxngDefaultEngines extends Migration
{
    public function up(): void
    {
        if (! $this->db->tableExists('settings')) {
            return;
        }
        $this->db->table('settings')->where('key', 'research.searxng_engines')->where('value', 'google,bing,duckduckgo')->update(['value' => '']);
        cache()->clean();
    }

    public function down(): void
    {
    }
}
