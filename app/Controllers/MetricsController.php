<?php

namespace App\Controllers;

use App\Libraries\Metrics;
use App\Libraries\Settings;
use CodeIgniter\HTTP\ResponseInterface;

/** Endpoint Prometheus: GET /metrics dengan header Authorization: Bearer <metrics.token>. */
class MetricsController extends BaseController
{
    public function index(): ResponseInterface
    {
        $token = (string) Settings::get('metrics.token');
        $given = preg_replace('/^Bearer\s+/i', '', $this->request->getHeaderLine('Authorization'));
        if ($token === '' || ! hash_equals($token, (string) $given)) {
            return $this->response->setStatusCode($token === '' ? 404 : 401)->setBody('');
        }

        return $this->response->setHeader('Content-Type', 'text/plain; version=0.0.4; charset=utf-8')->setHeader('Cache-Control', 'no-store')->setBody(Metrics::prometheus());
    }
}
