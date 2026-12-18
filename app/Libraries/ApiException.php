<?php

namespace App\Libraries;

use RuntimeException;

/** Kesalahan yang aman ditampilkan ke pengguna, dengan status HTTP. */
class ApiException extends RuntimeException
{
    public function __construct(string $message, private int $status = 400, private array $extra = [])
    {
        parent::__construct($message, $status);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function extra(): array
    {
        return $this->extra;
    }
}
