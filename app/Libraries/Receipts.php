<?php

namespace App\Libraries;

use Config\ChatAI;
use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * Kwitansi PDF untuk invoice lunas (paket langganan, paket token, top up saldo).
 * Dibuat on-the-fly dari data invoice; tidak disimpan di disk.
 */
final class Receipts
{
    /** Data kwitansi (dipakai PDF dan tes). */
    public static function data(array $inv): array
    {
        if (! in_array($inv['status'], ['paid', 'refunded'], true)) {
            throw new ApiException('Kwitansi hanya tersedia untuk invoice yang sudah lunas.', 409);
        }
        $db = db_connect();
        $ws = $db->table('workspaces')->select('name')->where('id', $inv['workspace_id'])->get()->getRowArray();
        $customer = $inv['created_by'] ? $db->table('users')->select('email')->where('id', $inv['created_by'])->get()->getRowArray() : null;
        $kind = $inv['kind'] ?? 'subscription';
        $item = match ($kind) {
            'topup'  => 'Top up saldo API',
            'tokens' => (($db->table('token_packs')->select('name')->where('id', $inv['token_pack_id'])->get()->getRowArray()['name'] ?? null) ?: 'Paket token')
                . ' · ' . number_format((int) $inv['tokens'], 0, ',', '.') . ' token',
            default  => 'Paket ' . ($db->table('plans')->select('name')->where('id', $inv['plan_id'])->get()->getRowArray()['name'] ?? '-') . ' · ' . (int) $inv['months'] . ' bulan',
        };
        $voucher = ! empty($inv['voucher_id']) ? ($db->table('vouchers')->select('code')->where('id', $inv['voucher_id'])->get()->getRowArray()['code'] ?? null) : null;
        $method = $inv['gateway'] === 'midtrans' ? 'Midtrans' : match ($inv['pay_method'] ?? null) {
            'qris' => 'QRIS', 'transfer' => 'Transfer bank', default => 'Manual',
        };
        $issuer = trim((string) Settings::get('billing.business_name')) ?: \App\Libraries\Util::appName();
        $lines = [['label' => $item, 'amount' => $kind === 'topup' ? (int) $inv['amount_minor'] - (int) ($inv['unique_code'] ?? 0) : ManualPayment::subtotal($inv)]];
        if ((int) ($inv['discount_minor'] ?? 0) > 0) {
            $lines[] = ['label' => 'Diskon voucher' . ($voucher ? ' ' . $voucher : ''), 'amount' => -(int) $inv['discount_minor']];
        }
        if ((int) ($inv['unique_code'] ?? 0) > 0) {
            $lines[] = ['label' => $kind === 'topup' ? 'Kode unik (ikut menjadi saldo)' : 'Kode unik pembayaran', 'amount' => (int) $inv['unique_code']];
        }

        $buyer = json_decode((string) ($inv['billing_snapshot'] ?? ''), true);
        $buyer = is_array($buyer) ? $buyer : Tax::profile((int) $inv['workspace_id']);
        $taxRate = (int) ($inv['tax_rate'] ?? 0);
        $tax = $taxRate > 0 ? ['rate' => $taxRate, 'tax' => (int) $inv['tax_minor'], 'dpp' => (int) $inv['amount_minor'] - (int) $inv['tax_minor']] : null;

        return [
            'issuer' => $issuer, 'issuer_npwp' => trim((string) Settings::get('billing.seller_npwp')), 'buyer' => $buyer, 'tax' => $tax,
            'refund' => $inv['status'] === 'refunded' ? ['amount' => (int) $inv['refund_minor'], 'at' => $inv['refunded_at'], 'note' => (string) $inv['refund_note']] : null, 'issuer_address' => trim((string) Settings::get('billing.business_address')),
            'number' => 'KW-' . preg_replace('/^[A-Z]+-/', '', $inv['invoice_number']), 'invoice_number' => $inv['invoice_number'],
            'paid_at' => $inv['paid_at'], 'workspace' => $ws['name'] ?? '-', 'customer' => $customer['email'] ?? '-',
            'method' => $method, 'lines' => $lines, 'total' => (int) $inv['amount_minor'], 'currency' => $inv['currency'],
        ];
    }

    public static function pdf(array $inv): string
    {
        $d = self::data($inv);
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $rp = static fn (int $n): string => ($n < 0 ? '− ' : '') . 'Rp ' . number_format(abs($n), 0, ',', '.');
        $rows = '';
        foreach ($d['lines'] as $l) {
            $rows .= '<tr><td>' . $e($l['label']) . '</td><td class="num">' . $rp($l['amount']) . '</td></tr>';
        }
        if ($d['tax']) {
            $rows .= '<tr class="sub"><td>Dasar Pengenaan Pajak (DPP)</td><td class="num">' . $rp($d['tax']['dpp']) . '</td></tr>'
                . '<tr class="sub"><td>PPN ' . $d['tax']['rate'] . '% (sudah termasuk dalam total)</td><td class="num">' . $rp($d['tax']['tax']) . '</td></tr>';
        }
        $buyer = $d['buyer'];
        $buyerRows = '';
        if (($buyer['name'] ?? '') !== '' || ($buyer['npwp'] ?? '') !== '') {
            $buyerRows .= '<tr><td class="k">Nama pembeli</td><td>' . $e((string) $buyer['name']) . '</td><td class="k">NPWP pembeli</td><td>' . $e((string) ($buyer['npwp'] ?: '-')) . '</td></tr>';
        }
        if (($buyer['address'] ?? '') !== '') {
            $buyerRows .= '<tr><td class="k">Alamat</td><td colspan="3">' . $e((string) $buyer['address']) . '</td></tr>';
        }
        $title = $d['tax'] ? 'FAKTUR / KWITANSI' : 'KWITANSI';
        $stamp = $d['refund'] ? '<span class="paid refund">REFUND</span>' : '<span class="paid">LUNAS</span>';
        $refundNote = $d['refund'] ? '<p class="refund-note">Invoice ini telah direfund sebesar ' . $rp($d['refund']['amount']) . ' pada ' . $e(gmdate('d-m-Y H:i', strtotime($d['refund']['at'] . ' UTC'))) . ' UTC'
            . ($d['refund']['note'] !== '' ? ' — ' . $e($d['refund']['note']) : '') . '.</p>' : '';
        $paid = gmdate('d-m-Y H:i', strtotime($d['paid_at'] . ' UTC')) . ' UTC';
        $css = 'body{font-family:"DejaVu Sans",sans-serif;font-size:10pt;color:#1f2433;margin:30px 34px}'
            . '.top{width:100%;border-bottom:2px solid #5b4ff5;padding-bottom:10px;margin-bottom:18px}.top td{vertical-align:top}'
            . '.issuer{font-size:15pt;font-weight:bold;color:#2a1f9e}.addr{color:#5a6180;font-size:8.5pt;white-space:pre-line}'
            . '.title{text-align:right;font-size:18pt;font-weight:bold;letter-spacing:2px}.paid{display:inline-block;margin-top:6px;padding:3px 10px;border:2px solid #15803d;color:#15803d;font-weight:bold;border-radius:4px}'
            . '.meta{width:100%;margin-bottom:16px}.meta td{padding:3px 0;font-size:9.5pt}.meta .k{color:#5a6180;width:120px}'
            . '.items{width:100%;border-collapse:collapse}.items th{background:#eef0f8;text-align:left;padding:7px 9px;font-size:9pt;color:#4a5272}'
            . '.items td{padding:8px 9px;border-bottom:1px solid #e3e6ef}.num{text-align:right;white-space:nowrap}'
            . '.total td{font-weight:bold;font-size:12pt;border-bottom:none;border-top:2px solid #1f2433}.foot{margin-top:28px;color:#7a819c;font-size:8pt}'
            . '.sub td{color:#5a6180;font-size:9pt}.refund{border-color:#b91c1c;color:#b91c1c}.refund-note{margin-top:14px;color:#b91c1c;font-size:9pt}.npwp{color:#5a6180;font-size:8.5pt}';
        $html = '<!doctype html><html><head><meta charset="utf-8"><style>' . $css . '</style></head><body>'
            . '<table class="top"><tr><td><div class="issuer">' . $e($d['issuer']) . '</div>' . ($d['issuer_address'] !== '' ? '<div class="addr">' . $e($d['issuer_address']) . '</div>' : '')
            . ($d['issuer_npwp'] !== '' ? '<div class="npwp">NPWP ' . $e($d['issuer_npwp']) . '</div>' : '') . '</td>'
            . '<td class="title">' . $title . '<br>' . $stamp . '</td></tr></table>'
            . '<table class="meta">'
            . '<tr><td class="k">No. kwitansi</td><td>' . $e($d['number']) . '</td><td class="k">Tanggal bayar</td><td>' . $e($paid) . '</td></tr>'
            . '<tr><td class="k">No. invoice</td><td>' . $e($d['invoice_number']) . '</td><td class="k">Metode</td><td>' . $e($d['method']) . '</td></tr>'
            . '<tr><td class="k">Diterima dari</td><td>' . $e($d['customer']) . '</td><td class="k">Workspace</td><td>' . $e($d['workspace']) . '</td></tr>'
            . $buyerRows . '</table>'
            . '<table class="items"><tr><th>Keterangan</th><th class="num">Jumlah</th></tr>' . $rows
            . '<tr class="total"><td>Total dibayar</td><td class="num">' . $rp($d['total']) . '</td></tr></table>' . $refundNote
            . '<p class="foot">Kwitansi ini dibuat otomatis oleh sistem dan sah tanpa tanda tangan. Dibuat ' . gmdate('d-m-Y H:i') . ' UTC.</p>'
            . '</body></html>';
        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('isJavascriptEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->addInfo('Title', 'Kwitansi ' . $d['invoice_number']);
        $dompdf->render();

        return (string) $dompdf->output();
    }
}
