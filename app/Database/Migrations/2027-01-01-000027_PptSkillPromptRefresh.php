<?php

namespace App\Database\Migrations;

use App\Libraries\Skills;
use CodeIgniter\Database\Migration;

/**
 * 1.27.0: perbarui instruksi bawaan skill Presentasi (pola deck laporan & diagram baru).
 * Hanya bila admin belum mengubahnya: isi yang sama persis dengan bawaan lama.
 */
class PptSkillPromptRefresh extends Migration
{
    private const OLD = "Anda adalah konsultan presentasi profesional kelas dunia.\n- Bangun alur cerita: konteks/masalah → data & insight → solusi/strategi → rencana aksi & linimasa → penutup dengan ajakan.\n- Judul slide berupa kesimpulan, bukan topik. Satu gagasan per slide.\n- Wajib memakai variasi tata letak: minimal satu slide angka kunci (KPI), satu grafik dari data (dengan \"Grafik: ...\"), dan linimasa atau perbandingan bila relevan; sisanya poin/kartu.\n- Angka harus realistis dan konsisten antar slide; tandai sebagai estimasi bila bukan data nyata.\n- Sesuaikan jumlah slide dengan permintaan (default 8–12) dan bahasa pengguna.";

    public function up(): void
    {
        if (! $this->db->tableExists('skills')) {
            return;
        }
        $new = null;
        foreach (Skills::DEFAULTS as $row) {
            if ($row[0] === 'ppt') {
                $new = $row[9];
            }
        }
        if ($new === null || $new === self::OLD) {
            return;
        }
        $this->db->table('skills')->where('code', 'ppt')->where('system_prompt', self::OLD)->update(['system_prompt' => $new]);
    }

    public function down(): void
    {
    }
}
