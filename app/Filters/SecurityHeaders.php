<?php

namespace App\Filters;

use App\Libraries\Util;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/** Header keamanan global: CSP ketat (tanpa inline), HSTS, XFO, nosniff, dll. */
class SecurityHeaders implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        // Respons yang menetapkan CSP sendiri (mis. pratinjau ter-sandbox) tidak ditimpa.
        if (! $response->hasHeader('Content-Security-Policy')) {
            // Cloudflare Turnstile (anti-robot) hanya diizinkan bila diaktifkan admin.
            $cf = '';
            try {
                $cf = \App\Libraries\Captcha::configured() ? ' https://challenges.cloudflare.com' : '';
            } catch (\Throwable) {
                // database belum siap (instalasi baru)
            }
            $response->setHeader('Content-Security-Policy', "default-src 'self'; img-src 'self' data: blob:; style-src 'self'; font-src 'self'; script-src 'self'{$cf}; connect-src 'self'{$cf}; frame-src 'self' blob:{$cf}; worker-src 'self'; manifest-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self' https://app.midtrans.com https://app.sandbox.midtrans.com");
            $response->setHeader('X-Frame-Options', 'DENY');
        }
        $response->setHeader('X-Content-Type-Options', 'nosniff');
        $response->setHeader('Referrer-Policy', 'same-origin');
        $response->setHeader('Permissions-Policy', 'camera=(), microphone=(self), geolocation=(), payment=()');
        $response->setHeader('Cross-Origin-Opener-Policy', 'same-origin');
        if ($request instanceof \CodeIgniter\HTTP\IncomingRequest && $request->isSecure()) {
            $response->setHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        if (! $response->hasHeader('X-Correlation-ID')) {
            $response->setHeader('X-Correlation-ID', Util::correlationId());
        }

        return $response;
    }
}
