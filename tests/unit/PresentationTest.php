<?php

use App\Libraries\Presentation;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * 1.23.0: mesin PPTX profesional.
 *
 * @internal
 */
final class PresentationTest extends CIUnitTestCase
{
    private const DECK = <<<'MD'
        # Strategi 2026
        Rapat direksi
        Tema: hijau

        ## Ringkasan
        Paragraf pembuka.
        - Satu
        - Dua: penjelasan dua
        > Catatan: bicara pelan

        ## Angka kunci
        - 38% | Pertumbuhan
        - Rp 4,2 M | Pendapatan

        # Bagian 2: Analisis

        ## Pendapatan per kuartal
        Grafik: garis
        | Kuartal | 2024 | 2025 |
        |---|---|---|
        | Q1 | 1.200 | 1.350,5 |
        | Q2 | 1.300 | 1.500 |
        | Q3 | 1.250 | 1.600 |

        ## Komposisi kanal
        | Kanal | Porsi |
        |---|---|
        | Toko | 60 |
        | Web | 40 |
        | Lain | 10 |

        ## Peta jalan
        - Q1 2026: Audit
        - Q2 2026: Uji coba
        - Q3 2026: Peluncuran

        ## Sebelum vs sesudah
        ### Sebelum
        - Lambat
        ### Sesudah
        - Cepat

        ## Tiga pilar
        - Efisiensi: kurangi biaya iklan
        - Loyalitas: program poin pelanggan
        - Konten: video pendek mingguan

        ## Suara pelanggan
        > "Cepat dan mudah." — Rina

        ## Rincian anggaran
        | Pos | Pemilik |
        |---|---|
        | Iklan | Tim A |
        | Konten | Tim B |

        ## Terima kasih
        Hubungi kami
        MD;

    public function testParseDeckAndPickLayouts(): void
    {
        $deck = Presentation::parse(self::DECK, 'cadangan');
        $this->assertSame('Strategi 2026', $deck['title']);
        $this->assertSame('Rapat direksi', $deck['subtitle']);
        $this->assertSame('hijau', $deck['theme']);
        $layouts = [];
        foreach ($deck['slides'] as $s) {
            $layouts[$s['title']] = Presentation::layoutOf($s);
        }
        $this->assertSame([
            'Ringkasan' => 'bullets', 'Angka kunci' => 'stats', 'Bagian 2: Analisis' => 'section', 'Pendapatan per kuartal' => 'chart',
            'Komposisi kanal' => 'chart', 'Peta jalan' => 'timeline', 'Sebelum vs sesudah' => 'columns', 'Tiga pilar' => 'cards',
            'Suara pelanggan' => 'quote', 'Rincian anggaran' => 'table', 'Terima kasih' => 'closing',
        ], $layouts);
        $this->assertSame(['bicara pelan'], $deck['slides'][0]['notes']);
        $this->assertSame('line', $deck['slides'][3]['chart']);
    }

    public function testNumbersAndChartData(): void
    {
        $this->assertSame(1200.0, Presentation::number('1.200'));
        $this->assertSame(1350.5, Presentation::number('1.350,5'));
        $this->assertSame(1234.5, Presentation::number('1,234.5'));
        $this->assertSame(12.5, Presentation::number('12,5%'));
        $this->assertSame(1200000.0, Presentation::number('Rp 1,2 juta'));
        $this->assertSame(-3.0, Presentation::number('-3'));
        $this->assertNull(Presentation::number('Tim A'));
        [$cats, $series] = Presentation::chartData([['Bulan', 'Nilai', 'Ket'], ['Jan', '10', 'a'], ['Feb', '12', 'b'], ['Total', '22', '']]);
        $this->assertSame(['Jan', 'Feb'], $cats, 'baris total tidak ikut digrafikkan');
        $this->assertSame(['Nilai' => [10.0, 12.0]], $series);
        $this->assertNull(Presentation::chartData([['Nama', 'Unit'], ['A', 'X'], ['B', 'Y']]));
        $this->assertSame(['45%', 'Kenaikan penjualan'], Presentation::statParts('45% | Kenaikan penjualan'));
        $this->assertNull(Presentation::statParts('Penjualan naik'));
        $this->assertSame(['Tahap 2', 'Migrasi data'], Presentation::stepParts('Tahap 2: Migrasi data'));
    }

    public function testBuildsValidPptxWithNativeCharts(): void
    {
        $path = WRITEPATH . 'uploads/phpunit-deck.pptx';
        @mkdir(dirname($path), 0750, true);
        Presentation::build($path, self::DECK . "\n## Banyak poin\n" . implode("\n", array_map(static fn ($i) => "- Poin nomor {$i} yang cukup panjang untuk diuji", range(1, 9))), 'x');
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $slides = $charts = $embedded = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (str_ends_with($name, '.xml') || str_ends_with($name, '.rels')) {
                $this->assertNotFalse(@simplexml_load_string($zip->getFromIndex($i)), 'XML rusak: ' . $name);
            }
            $slides += (int) preg_match('#^ppt/slides/slide\d+\.xml$#', $name);
            $charts += (int) preg_match('#^ppt/charts/chart[^/]*\.xml$#', $name);
            $embedded += (int) preg_match('#^ppt/embeddings/.*\.xlsx$#', $name);
        }
        // sampul + agenda + 11 slide + "Banyak poin" dipecah jadi 2 (9 poin)
        $this->assertSame(15, $slides);
        $this->assertSame(2, $charts, 'grafik asli PowerPoint');
        $this->assertSame(2, $embedded, 'data grafik bisa diedit di PowerPoint');
        $all = '';
        for ($i = 1; $i <= $slides; $i++) {
            $all .= $zip->getFromName("ppt/slides/slide{$i}.xml");
        }
        $this->assertStringContainsString('Agenda', $all);
        $this->assertStringContainsString('(lanjutan)', $all);
        $this->assertStringContainsString('15803D', $all, 'tema hijau dipakai');
        $zip->close();
        @unlink($path);
    }

    /** 1.27.0: pola laporan (gaya deck analisis) dan diagram infografis. */
    private const REPORT = <<<'MD'
        # Laporan Outdoor
        Per Desember
        Tema: merah
        Sumber: rekap outdoor 2026

        ## Realisasi baru separuh dari plan
        - Rp1.193 jt | Plan 2026
        - **Rp598 jt** | Actual 2026
        - Distrik: IND 1 naik paling besar
        - Data: 148 baris tanpa brand

        ## Plan vs actual per distrik
        Grafik: kolom
        | Distrik | Plan 2026 | Actual 2026 |
        |---|---|---|
        | PKU 1 | 232 | 46 |
        | PKU 2 | 359 | 218 |
        - 20% | PKU 1 realisasi
        - 61% | PKU 2 realisasi

        ## Komposisi data
        Grafik: donat
        | Status | Baris |
        |---|---|
        | Lama | 393 |
        | Baru | 49 |

        | Komponen | Plan | Propose | Selisih |
        |---|---|---|---|
        | Pajak | 489 | 457 | -32 |
        | Sewa | 95 | 111 | +16 |
        | Total | 584 | 568 | -16 |

        ## Alur pengajuan
        - Tahap 1: Rekap — kumpulkan data
        - Tahap 2: Validasi — cek rumus
        - Tahap 3: Persetujuan — ajukan ke regional

        ## Piramida prioritas
        - Billboard: dampak tertinggi
        - Papan nama: jangkauan luas
        - Spanduk: event musiman

        ## Corong konversi lokasi
        - Usulan: 120 lokasi
        - Survei: 78 lokasi
        - Disetujui: 49 lokasi

        ## Siklus evaluasi bulanan
        - Rencana: tetapkan target
        - Pasang: eksekusi
        - Evaluasi: bandingkan dengan plan

        ## Rekomendasi tindak lanjut
        - Isi brand: 148 baris kosong
        - Perbaiki rumus: kolom #REF!
        - Tinjau batal: tiga baris IND 1

        ## Ringkasan
        Sumber: catatan rapat
        Layout: baris
        - Fokus: distrik tertinggal
        - Waktu: kuartal pertama
        MD;

    public function testReportPatterns(): void
    {
        $deck = Presentation::parse(self::REPORT, 'x');
        $this->assertSame('rekap outdoor 2026', $deck['source']);
        $layouts = [];
        foreach ($deck['slides'] as $s) {
            $layouts[$s['title']] = Presentation::layoutOf($s);
        }
        $this->assertSame([
            'Realisasi baru separuh dari plan' => 'stats', 'Plan vs actual per distrik' => 'chart', 'Komposisi data' => 'chart',
            'Alur pengajuan' => 'process', 'Piramida prioritas' => 'pyramid', 'Corong konversi lokasi' => 'funnel',
            'Siklus evaluasi bulanan' => 'cycle', 'Rekomendasi tindak lanjut' => 'actions', 'Ringkasan' => 'rows',
        ], $layouts);
        $kpi = $deck['slides'][0]['items'];
        $this->assertStringStartsWith('!', $kpi[1], 'nilai tebal = kartu sorotan');
        $this->assertSame(['Rp598 jt', 'Actual 2026'], Presentation::statParts($kpi[1]));
        $this->assertFalse(str_starts_with($kpi[0], '!'));
        $this->assertCount(2, $deck['slides'][2]['tables'], 'tabel kedua = rincian samping grafik');
        $this->assertSame(['20% | PKU 1 realisasi', '61% | PKU 2 realisasi'], $deck['slides'][1]['items'], 'butir tepat di bawah tabel tetap butir');
        $this->assertCount(3, $deck['slides'][1]['table']);
        $this->assertSame('catatan rapat', $deck['slides'][8]['source']);

        $path = WRITEPATH . 'uploads/phpunit-report.pptx';
        @mkdir(dirname($path), 0750, true);
        Presentation::build($path, self::REPORT, 'x');
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $all = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (str_ends_with($name, '.xml')) {
                $this->assertNotFalse(@simplexml_load_string($zip->getFromIndex($i)), 'XML rusak: ' . $name);
            }
            if (preg_match('#^ppt/slides/slide\d+\.xml$#', $name)) {
                $all .= $zip->getFromIndex($i);
            }
        }
        $chart = $zip->getFromName('ppt/charts/' . basename(array_values(array_filter(array_map([$zip, 'getNameIndex'], range(0, $zip->numFiles - 1)), static fn ($n) => preg_match('#^ppt/charts/chart[^/]*\.xml$#', (string) $n)))[0]));
        $zip->close();
        @unlink($path);
        $this->assertStringContainsString('Sumber: rekap outdoor 2026', $all);
        $this->assertStringContainsString('Sumber: catatan rapat', $all);
        $this->assertStringContainsString('prstGeom prst="chevron"', $all);
        $this->assertStringContainsString('prstGeom prst="trapezoid"', $all);
        $this->assertStringContainsString('<a:t><![CDATA[442]]></a:t>', $all, 'total di tengah donat');
        $this->assertStringContainsString('Selisih', $all);
        $this->assertStringContainsString('anchor="ctr"', $all);
        $this->assertStringNotContainsString('anchorCtr="1"', $all);
        $this->assertNotFalse($chart);
    }
}
