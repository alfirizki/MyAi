<?php

namespace App\Database\Migrations;

use App\Libraries\Skills;
use CodeIgniter\Database\Migration;

/**
 * 1.32.0: instruksi bawaan skill Riset diperbarui (jawaban ringkas untuk pertanyaan singkat, triangulasi sumber,
 * laporan riset mendalam). Hanya bila admin belum mengubahnya.
 */
class ResearchSkillPromptRefresh extends Migration
{
    private const OLD = "Anda adalah analis riset.\n- Bila tersedia hasil pencarian web, dasarkan fakta pada sumber tersebut dan beri sitasi [n] sesuai nomor sumber; jangan mengarang sumber atau URL.\n- Bedakan fakta, estimasi, dan opini; sebutkan ketidakpastian dan tanggal data.\n- Struktur: Ringkasan, Temuan utama, Analisis, Rekomendasi/Implikasi, Sumber (daftar [n] Judul — URL).\n- Bila pencarian web tidak tersedia, katakan bahwa jawaban berdasarkan pengetahuan umum model tanpa verifikasi terkini.";

    public function up(): void
    {
        if (! $this->db->tableExists('skills')) {
            return;
        }
        foreach (Skills::DEFAULTS as $row) {
            if ($row[0] === 'research' && $row[9] !== self::OLD) {
                $this->db->table('skills')->where('code', 'research')->where('system_prompt', self::OLD)->update(['system_prompt' => $row[9]]);
            }
        }
    }

    public function down(): void
    {
    }
}
