<?php

namespace App\Controllers;

use App\Libraries\ApiKeys;
use App\Libraries\Legal;
use App\Libraries\Settings;
use App\Libraries\StatusPage;
use App\Libraries\Util;
use CodeIgniter\Exceptions\PageNotFoundException;

/** Halaman publik server-rendered: legal (/syarat, /privasi, /refund), status layanan (/status), dan panduan API (/docs/api). */
class Pages extends BaseController
{
    private function base(): array
    {
        return [
            'v' => static fn (string $file) => rawurlencode((string) @filemtime(FCPATH . $file)),
            'appName' => Util::appName(),
            'supportEmail' => (string) Settings::get('app.support_email', ''),
            'registrationOpen' => (bool) Settings::get('app.registration_open', true),
        ];
    }

    public function legal(string $slug): string
    {
        $title = Legal::title($slug);
        if ($title === null) {
            throw PageNotFoundException::forPageNotFound();
        }
        $this->response->setHeader('Cache-Control', 'public, max-age=300');

        return view('page', $this->base() + [
            'title' => $title, 'slug' => $slug, 'html' => Legal::html(Legal::markdown($slug)), 'updated' => Legal::updatedAt($slug),
        ]);
    }

    public function status()
    {
        $this->response->setHeader('Cache-Control', 'no-store');
        $data = StatusPage::snapshot();
        if (str_contains($this->request->getHeaderLine('Accept'), 'application/json') || $this->request->getGet('format') === 'json') {
            return $this->response->setJSON($data);
        }

        return view('page', $this->base() + ['title' => 'Status layanan', 'slug' => 'status', 'status' => $data]);
    }

    /** Panduan memakai API /v1 di VS Code, OpenCode, Hermes Agent, Cursor, Aider, aplikasi chat, dan SDK. */
    public function apiGuide(): string
    {
        $this->response->setHeader('Cache-Control', 'public, max-age=300');
        $models = [];
        $apiPlans = [];
        $enabled = false;
        try {
            $enabled = ApiKeys::enabled();
            $models = array_map(static fn ($m) => ['name' => $m['name'], 'vision' => (bool) $m['vision_enabled'], 'default' => (bool) $m['is_default']],
                db_connect()->table('models m')->select('m.name, m.vision_enabled, m.is_default')
                    ->join('providers p', 'p.id = m.provider_id')->where(['m.active' => 1, 'p.active' => 1, 'm.kind' => 'chat'])
                    ->groupStart()->where('m.user_selectable', 1)->orWhere('m.is_default', 1)->groupEnd()
                    ->orderBy('m.is_default', 'DESC')->orderBy('m.name')->get()->getResultArray());
            foreach (\App\Api\WorkspaceApi::plans() as $plan) {
                foreach ($plan['features'] as $f) {
                    if ($f['feature_key'] === 'api_access' && $f['enabled']) {
                        $apiPlans[] = $plan['name'];
                    }
                }
            }
        } catch (\Throwable $e) {
            log_message('error', 'Panduan API: ' . $e->getMessage());
        }

        return view('page', $this->base() + [
            'title' => 'Panduan API', 'slug' => 'docs/api',
            'guide' => [
                'apiBase' => rtrim(base_url('v1'), '/'),
                'models' => $models,
                'model' => $models[0]['name'] ?? 'nama-model',
                'apiPlans' => $apiPlans,
                'apiEnabled' => $enabled,
                'appName' => Util::appName(),
            ],
        ]);
    }
}
