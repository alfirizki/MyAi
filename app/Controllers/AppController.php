<?php

namespace App\Controllers;

use App\Api\Dispatcher;
use CodeIgniter\HTTP\ResponseInterface;

/** Satu pintu: tanpa ?action= → SPA; dengan ?action= → API JSON. */
class AppController extends BaseController
{
    public function index(): ResponseInterface|string
    {
        $action = $this->request->getGet('action');
        if (is_string($action) && $action !== '') {
            return Dispatcher::handle($this->request, $this->response, $action);
        }
        if ($this->request->getMethod() !== 'GET') {
            return $this->response->setStatusCode(405);
        }
        $this->response->setHeader('Cache-Control', 'no-store');
        $path = trim($this->request->getUri()->getPath(), '/');
        if ($path === '' && $this->request->getUri()->getQuery() === '' && \App\Libraries\Auth::user() === null) {
            return $this->landing();
        }

        return view('spa', [
            'v' => static fn (string $file) => rawurlencode((string) @filemtime(FCPATH . $file)),
            'appName' => \App\Libraries\Util::appName(),
        ]);
    }

    /** Landing page publik (server-rendered) untuk pengunjung yang belum masuk. Paket, model, harga token, dan paket token diambil dari data admin. */
    private function landing(): string
    {
        $skills = [];
        $plans = [];
        $models = [];
        $packs = [];
        try {
            $skills = array_map([\App\Libraries\Skills::class, 'publicView'],
                db_connect()->table('skills')->where('active', 1)->orderBy('sort_order')->get()->getResultArray());
            $plans = \App\Api\WorkspaceApi::plans();
            $models = array_map(static fn ($m) => [
                'name' => $m['name'], 'vision' => (bool) $m['vision_enabled'], 'is_default' => (bool) $m['is_default'],
                'input' => $m['price_input'] === null ? null : (float) $m['price_input'], 'output' => $m['price_output'] === null ? null : (float) $m['price_output'],
            ], db_connect()->table('models m')->select('m.name, m.vision_enabled, m.is_default, m.price_input, m.price_output')
                ->join('providers p', 'p.id = m.provider_id')->where(['m.active' => 1, 'p.active' => 1, 'm.kind' => 'chat'])
                ->groupStart()->where('m.user_selectable', 1)->orWhere('m.is_default', 1)->groupEnd()
                ->orderBy('m.is_default', 'DESC')->orderBy('m.name')->get()->getResultArray());
            $packs = \App\Libraries\TokenWallet::packs();
        } catch (\Throwable $e) {
            log_message('error', 'Landing: ' . $e->getMessage());
        }
        $status = null;
        try {
            $status = \App\Libraries\StatusPage::snapshot();
        } catch (\Throwable) {
            // status belum bisa dihitung
        }
        $manual = false;
        $midtrans = false;
        try {
            $manual = \App\Libraries\ManualPayment::configured();
            $midtrans = \App\Libraries\Midtrans::configured();
        } catch (\Throwable) {
            // pengaturan pembayaran belum tersedia
        }

        return view('landing', [
            'v' => static fn (string $file) => rawurlencode((string) @filemtime(FCPATH . $file)),
            'appName' => \App\Libraries\Util::appName(),
            'tagline' => trim((string) \App\Libraries\Settings::get('app.tagline')),
            'version' => \App\Libraries\Version::current(),
            'skills' => $skills,
            'plans' => $plans,
            'models' => $models,
            'packs' => $packs,
            'billingMode' => \App\Libraries\Credit::mode(),
            'apiEnabled' => \App\Libraries\ApiKeys::enabled(),
            'payment' => ['manual' => $manual, 'midtrans' => $midtrans],
            'cookieBanner' => (bool) \App\Libraries\Settings::get('privacy.cookie_banner'),
            'cookieText' => trim((string) \App\Libraries\Settings::get('privacy.cookie_text')),
            'registrationOpen' => (bool) \App\Libraries\Settings::get('app.registration_open', true),
            'supportEmail' => (string) \App\Libraries\Settings::get('app.support_email', ''),
            'yearlyDiscount' => (int) \App\Libraries\Settings::get('billing.yearly_discount_pct'),
            'status' => $status,
        ]);
    }

    /** Manifest PWA dengan nama aplikasi dari Pengaturan sistem. */
    public function manifest(): ResponseInterface
    {
        $name = \App\Libraries\Util::appName();
        $tagline = trim((string) \App\Libraries\Settings::get('app.tagline')) ?: 'Asisten AI untuk dokumen, riset, kode dan gambar.';
        $icon = static fn (string $size, ?string $purpose = null, string $file = '') => array_filter(['src' => '/icons/' . ($file ?: 'icon-' . $size) . '.png', 'sizes' => $size . 'x' . $size, 'type' => 'image/png', 'purpose' => $purpose]);
        $data = [
            'name' => $name, 'short_name' => mb_strlen($name) > 12 ? mb_substr($name, 0, 12) : $name, 'description' => $tagline,
            'id' => '/', 'start_url' => '/?source=pwa', 'scope' => '/', 'display' => 'standalone',
            'background_color' => '#0c0f1c', 'theme_color' => '#5b4ff5', 'lang' => 'id',
            'icons' => [$icon('192'), $icon('512'), $icon('512', 'maskable', 'maskable-512')],
            'shortcuts' => [['name' => 'Percakapan baru', 'url' => '/?source=pwa', 'icons' => [['src' => '/icons/icon-192.png', 'sizes' => '192x192']]]],
        ];

        $this->response->removeHeader('Cache-Control');

        return $this->response->setHeader('Content-Type', 'application/manifest+json; charset=utf-8')->setHeader('Cache-Control', 'public, max-age=3600')
            ->setBody(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }
}
