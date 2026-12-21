<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * Modal (tarif provider) & harga jual model.
 *
 * - Tarif provider bisa diambil otomatis dari katalog publik Tokenku (tokenku.cloud),
 *   dihitung ke Rupiah per 1 juta token memakai kurs isi saldo normal Tokenku.
 * - Harga jual = modal × (1 + markup%), dibulatkan ke atas 2 desimal.
 */
final class ProviderTariffs
{
    public const TOKENKU_HOST = 'tokenku.cloud';
    private const TOKENKU_BASE = 'https://tokenku.cloud';
    /** Kurs cadangan bila /api/topup-policy tidak bisa dibaca (token saldo per Rp1). */
    private const TOKENKU_FALLBACK_RATE = 3000;

    public static function markupPercent(): int
    {
        return max(0, min(1000, (int) Settings::get('billing.markup_percent', 20)));
    }

    public static function autoPrice(): bool
    {
        return (bool) Settings::get('billing.markup_auto', true);
    }

    /** Harga jual dari modal. null tetap null. */
    public static function sellPrice(?float $cost, ?int $percent = null): ?float
    {
        if ($cost === null) {
            return null;
        }
        $p = $percent ?? self::markupPercent();

        return ceil(round($cost * (100 + $p) / 100, 4) * 100) / 100;
    }

    public static function isTokenku(array $provider): bool
    {
        $host = strtolower((string) parse_url((string) ($provider['url'] ?? ''), PHP_URL_HOST));

        return $host === self::TOKENKU_HOST || str_ends_with($host, '.' . self::TOKENKU_HOST);
    }

    /**
     * Tarif Tokenku: upstream => [cost_input, cost_output, cost_request] (Rupiah; per 1 juta token / per gambar).
     *
     * @return array<string, array{0: ?float, 1: ?float, 2: ?float}>
     */
    public static function tokenkuCosts(): array
    {
        $res = SafeHttp::send('GET', self::TOKENKU_BASE . '/api/catalog', ['Accept: application/json'], null, 20, false, null, 'tariffs.catalog');
        $catalog = json_decode((string) $res['body'], true);
        if ((int) $res['status'] !== 200 || ! is_array($catalog['data'] ?? null)) {
            throw new ApiException('Katalog tarif Tokenku tidak bisa dibaca (HTTP ' . (int) $res['status'] . ').', 502);
        }
        $rate = self::TOKENKU_FALLBACK_RATE;
        try {
            $pol = SafeHttp::send('GET', self::TOKENKU_BASE . '/api/topup-policy', ['Accept: application/json'], null, 15, false, null, 'tariffs.policy');
            $policy = json_decode((string) $pol['body'], true);
            if ((int) $pol['status'] === 200 && (float) ($policy['credits_per_idr'] ?? 0) > 0) {
                $rate = (float) $policy['credits_per_idr'];
            }
        } catch (\Throwable) {
            // pakai kurs cadangan
        }

        return self::parseTokenku($catalog['data'], $rate);
    }

    /** @internal dipisah agar bisa diuji tanpa jaringan. */
    public static function parseTokenku(array $items, float $creditsPerIdr): array
    {
        $byId = [];
        foreach ($items as $m) {
            if (is_array($m) && isset($m['id'])) {
                $byId[(string) $m['id']] = $m;
            }
        }
        $out = [];
        foreach ($byId as $id => $m) {
            $pricing = $m['pricing'] ?? null;
            // Model "Auto" tanpa tarif sendiri: pakai tarif & pengali tertinggi dari kisaran (aman untuk modal).
            $mult = isset($m['multiplier_range'][1]) ? (float) $m['multiplier_range'][1]
                : (float) ($m['effective_multiplier'] ?? (($pricing['multiplier_bps'] ?? 10000) / 10000));
            if (! is_array($pricing)) {
                $pricing = null;
                foreach ($byId as $other) {
                    if (is_array($other['pricing'] ?? null)) {
                        $pricing = $other['pricing'];
                        break;
                    }
                }
                if ($pricing === null) {
                    continue;
                }
            }
            $mult = $mult > 0 ? $mult : 1.0;
            $toIdr = ($pricing['billing_mode'] ?? 'credits') === 'monetary'
                ? static fn ($v) => $v === null ? null : (float) $v / 1e9 * $mult        // nano-IDR
                : static fn ($v) => $v === null ? null : (float) $v / $creditsPerIdr * $mult; // token saldo
            $round = static fn (?float $v) => $v === null ? null : round($v, 4);
            $out[$id] = [
                $round($toIdr($pricing['input_per_million'] ?? null)),
                $round($toIdr($pricing['output_per_million'] ?? null)),
                $round($toIdr($pricing['per_image'] ?? null)),
            ];
        }

        return $out;
    }

    /**
     * Isi modal model milik provider dari katalog tarifnya (saat ini: Tokenku).
     * Bila harga jual otomatis aktif, harga jual ikut dihitung ulang.
     *
     * @return array{updated:int, missing:int}|null null bila provider tidak punya sumber tarif
     */
    public static function syncProvider(array $provider): ?array
    {
        if (! self::isTokenku($provider)) {
            return null;
        }
        $costs = self::tokenkuCosts();
        $db = db_connect();
        $updated = 0;
        $missing = 0;
        $auto = self::autoPrice();
        foreach ($db->table('models')->where('provider_id', $provider['id'])->get()->getResultArray() as $m) {
            $c = $costs[$m['upstream']] ?? null;
            if ($c === null) {
                $missing++;
                continue;
            }
            $data = ['cost_input' => $c[0], 'cost_output' => $c[1], 'cost_request' => $c[2]];
            if ($auto) {
                $data += ['price_input' => self::sellPrice($c[0]), 'price_output' => self::sellPrice($c[1]), 'price_request' => self::sellPrice($c[2])];
            }
            $db->table('models')->where('id', $m['id'])->update($data);
            $updated++;
        }

        return ['updated' => $updated, 'missing' => $missing];
    }

    /** Hitung ulang harga jual semua model yang modalnya terisi. */
    public static function repriceAll(?int $percent = null): int
    {
        $db = db_connect();
        $n = 0;
        $rows = $db->table('models')->groupStart()->where('cost_input IS NOT NULL')->orWhere('cost_output IS NOT NULL')->orWhere('cost_request IS NOT NULL')->groupEnd()->get()->getResultArray();
        foreach ($rows as $m) {
            $db->table('models')->where('id', $m['id'])->update([
                'price_input'   => $m['cost_input'] === null ? $m['price_input'] : self::sellPrice((float) $m['cost_input'], $percent),
                'price_output'  => $m['cost_output'] === null ? $m['price_output'] : self::sellPrice((float) $m['cost_output'], $percent),
                'price_request' => $m['cost_request'] === null ? $m['price_request'] : self::sellPrice((float) $m['cost_request'], $percent),
            ]);
            $n++;
        }

        return $n;
    }
}
