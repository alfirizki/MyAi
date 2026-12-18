<?php

namespace App\Libraries;

/** Enkripsi server-side (CI4 Encryption, kunci dari .env) untuk API key provider & secret 2FA. */
final class Secrets
{
    public static function encrypt(string $plain): string
    {
        return base64_encode(service('encrypter')->encrypt($plain));
    }

    public static function decrypt(?string $cipher): ?string
    {
        if ($cipher === null || $cipher === '') {
            return null;
        }

        try {
            return service('encrypter')->decrypt(base64_decode($cipher, true) ?: '');
        } catch (\Throwable) {
            return null;
        }
    }
}
