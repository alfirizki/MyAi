<?php

namespace App\Libraries;

/** Token CSRF sinkron di session, dikirim klien lewat header X-CSRF-Token. */
final class Csrf
{
    public static function token(): string
    {
        $session = session();
        $token = $session->get('csrf');
        if (! is_string($token) || strlen($token) !== 64) {
            $token = Util::token();
            $session->set('csrf', $token);
        }

        return $token;
    }

    public static function rotate(): string
    {
        $token = Util::token();
        session()->set('csrf', $token);

        return $token;
    }

    public static function verify(string $header): bool
    {
        $token = session()->get('csrf');

        return is_string($token) && $header !== '' && hash_equals($token, $header);
    }
}
