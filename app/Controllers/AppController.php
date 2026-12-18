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
            'appName' => config(\Config\ChatAI::class)->appName,
        ]);
    }

    /** Landing page publik (server-rendered) untuk pengunjung yang belum masuk. */
    private function landing(): string
    {
        $skills = [];
        $plans = [];
        try {
            $skills = array_map([\App\Libraries\Skills::class, 'publicView'],
                db_connect()->table('skills')->where('active', 1)->orderBy('sort_order')->get()->getResultArray());
            $plans = \App\Api\WorkspaceApi::plans();
        } catch (\Throwable $e) {
            log_message('error', 'Landing: ' . $e->getMessage());
        }

        return view('landing', [
            'v' => static fn (string $file) => rawurlencode((string) @filemtime(FCPATH . $file)),
            'appName' => config(\Config\ChatAI::class)->appName,
            'skills' => $skills,
            'plans' => $plans,
            'registrationOpen' => (bool) \App\Libraries\Settings::get('app.registration_open', true),
            'supportEmail' => (string) \App\Libraries\Settings::get('app.support_email', ''),
            'yearlyDiscount' => (int) \App\Libraries\Settings::get('billing.yearly_discount_pct', 0),
        ]);
    }
}
