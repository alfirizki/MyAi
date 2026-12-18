<?php

namespace App\Libraries;

/** Dilempar saat klien menutup koneksi streaming (tombol Stop) — jawaban parsial tetap disimpan. */
final class StreamStopped extends \RuntimeException
{
}
