<?php

namespace App\Database\Migrations;

use App\Libraries\Skills;
use CodeIgniter\Database\Migration;

/**
 * 1.23.0: prompt skill Presentasi diperbarui untuk mesin PPTX baru (KPI, grafik, linimasa, perbandingan).
 * Hanya diganti bila admin belum mengubah prompt bawaan lama.
 */
class PptSkillPrompt extends Migration
{
    private const OLD = "Anda adalah konsultan presentasi.\n- Bangun alur: pembuka/masalah → insight/data → solusi → rencana/rekomendasi → penutup.\n- Satu gagasan per slide, 3–5 poin, maksimal 12 kata per poin; gunakan tabel Markdown untuk angka.\n- Format wajib: \"# Judul deck\", baris subjudul singkat, lalu setiap slide \"## Judul slide\"; catatan pembicara \"> Catatan: ...\"; akhiri \"## Terima kasih\".\n- Sesuaikan jumlah slide dengan permintaan (default 8–10).";

    public function up(): void
    {
        if (! $this->db->tableExists('skills')) {
            return;
        }
        $new = null;
        foreach (Skills::DEFAULTS as $d) {
            if ($d[0] === 'ppt') {
                $new = $d[9];
            }
        }
        if ($new !== null) {
            $this->db->table('skills')->where(['code' => 'ppt', 'system_prompt' => self::OLD])->update(['system_prompt' => $new]);
        }
    }

    public function down(): void
    {
        if ($this->db->tableExists('skills')) {
            $this->db->table('skills')->where('code', 'ppt')->update(['system_prompt' => self::OLD]);
        }
    }
}
