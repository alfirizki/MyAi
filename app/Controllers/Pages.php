<?php

namespace App\Controllers;

use App\Libraries\Legal;
use App\Libraries\Settings;
use App\Libraries\StatusPage;
use App\Libraries\Util;
use CodeIgniter\Exceptions\PageNotFoundException;

/** Halaman publik server-rendered: legal (/syarat, /privasi, /refund) dan status layanan (/status). */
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
}
