<?php

namespace App\Libraries;

use Config\ChatAI;

/**
 * Klien provider OpenAI-compatible dengan proteksi SSRF:
 * - hanya https:// (kecuali mode pengembangan),
 * - host di-resolve lalu semua IP wajib publik (tolak private/loopback/link-local/reserved),
 * - koneksi dipin ke IP hasil validasi (CURLOPT_RESOLVE) untuk mencegah DNS rebinding,
 * - redirect dimatikan, ukuran respons dibatasi.
 */
final class ProviderClient
{
    private const MAX_RESPONSE = 8 * 1024 * 1024;

    public static function normalizeUrl(string $url): string
    {
        $url = rtrim(trim($url), '/');
        $parts = parse_url($url);
        $allowPrivate = config(ChatAI::class)->allowPrivateProviderHosts;
        if (! $parts || empty($parts['host']) || ! in_array($parts['scheme'] ?? '', $allowPrivate ? ['https', 'http'] : ['https'], true)) {
            throw new ApiException('URL provider harus diawali https:// dan valid.', 422);
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new ApiException('URL provider tidak boleh memuat kredensial, query, atau fragment.', 422);
        }
        if (strlen($url) > 255) {
            throw new ApiException('URL provider terlalu panjang.', 422);
        }

        return $url;
    }

    private static function headers(array $provider): array
    {
        $key = Secrets::decrypt($provider['api_key_enc'] ?? null);

        return array_merge(['Accept: application/json', 'Content-Type: application/json'], $key ? ['Authorization: Bearer ' . $key] : []);
    }

    private static function decode(array $res): array
    {
        $json = json_decode($res['body'], true);
        if ($res['status'] >= 400) {
            $msg = is_array($json) ? ($json['error']['message'] ?? $json['error'] ?? $json['message'] ?? null) : null;
            throw new ApiException('Provider menolak permintaan (HTTP ' . $res['status'] . ')' . (is_string($msg) ? ': ' . mb_substr($msg, 0, 200) : '.'), 502,
                ['upstream_status' => (int) $res['status'], 'upstream_message' => is_string($msg) ? mb_substr($msg, 0, 300) : null]);
        }
        if (! is_array($json)) {
            throw new ApiException('Respons provider bukan JSON yang valid.', 502);
        }

        return $json;
    }

    private static function request(array $provider, string $method, string $path, ?array $body = null, ?int $timeout = null, string $span = 'provider'): array
    {
        $cfg = config(ChatAI::class);
        $res = SafeHttp::send($method, self::normalizeUrl($provider['url']) . $path, self::headers($provider),
            $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $timeout ?? $cfg->providerTimeoutSeconds, $cfg->allowPrivateProviderHosts, null, $span);

        return self::decode($res);
    }

    /**
     * Chat streaming (SSE OpenAI-compatible). $onDelta dipanggil per potongan teks.
     * @return array{content:string, usage:?array}
     */
    public static function chatStream(array $provider, string $model, array $messages, int $maxTokens, callable $onDelta): array
    {
        $cfg = config(ChatAI::class);
        $buffer = '';
        $content = '';
        $usage = null;
        $parse = static function (string $chunk) use (&$buffer, &$content, &$usage, $onDelta): void {
            $buffer .= $chunk;
            while (($pos = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $pos));
                $buffer = substr($buffer, $pos + 1);
                if (! str_starts_with($line, 'data:')) {
                    continue;
                }
                $data = trim(substr($line, 5));
                if ($data === '[DONE]') {
                    continue;
                }
                $json = json_decode($data, true);
                if (! is_array($json)) {
                    continue;
                }
                if (! empty($json['usage']) && is_array($json['usage'])) {
                    $usage = $json['usage'];
                }
                $delta = $json['choices'][0]['delta']['content'] ?? null;
                if (is_string($delta) && $delta !== '') {
                    $content .= $delta;
                    $onDelta($delta);
                }
            }
        };
        $res = SafeHttp::send('POST', self::normalizeUrl($provider['url']) . '/chat/completions',
            array_merge(self::headers($provider), ['Accept: text/event-stream']),
            json_encode(['model' => $model, 'messages' => $messages, 'max_tokens' => $maxTokens, 'stream' => true, 'stream_options' => ['include_usage' => true]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $cfg->providerTimeoutSeconds, $cfg->allowPrivateProviderHosts, $parse, 'provider.chat_stream');
        if ($res['status'] >= 400) {
            self::decode($res);
        }
        $parse("\n");
        if (trim($content) === '') {
            // Provider tidak mendukung stream: respons JSON biasa.
            $json = json_decode($res['body'], true);
            $text = is_array($json) ? ($json['choices'][0]['message']['content'] ?? null) : null;
            if (! is_string($text) || trim($text) === '') {
                throw new ApiException('Provider mengembalikan jawaban kosong.', 502);
            }
            $onDelta($text);

            return ['content' => $text, 'usage' => $json['usage'] ?? null];
        }

        return ['content' => $content, 'usage' => $usage];
    }

    /**
     * Chat completion generik untuk layanan API /v1: $body sudah divalidasi (model upstream, messages, parameter sampling).
     * Bila $onDelta diberikan, memakai streaming SSE upstream dan memanggil $onDelta per potongan teks.
     * @return array{content:string, usage:?array, finish_reason:?string}
     */
    public static function completion(array $provider, array $body, ?callable $onDelta = null): array
    {
        $cfg = config(ChatAI::class);
        if ($onDelta === null) {
            $json = self::request($provider, 'POST', '/chat/completions', ['stream' => false] + $body, null, 'provider.api');
            $content = $json['choices'][0]['message']['content'] ?? '';
            if (is_array($content)) {
                $content = implode('', array_map(static fn ($p) => is_array($p) ? ($p['text'] ?? '') : (string) $p, $content));
            }

            return ['content' => (string) $content, 'usage' => is_array($json['usage'] ?? null) ? $json['usage'] : null,
                'finish_reason' => is_string($json['choices'][0]['finish_reason'] ?? null) ? $json['choices'][0]['finish_reason'] : null];
        }
        $buffer = '';
        $content = '';
        $usage = null;
        $finish = null;
        $parse = static function (string $chunk) use (&$buffer, &$content, &$usage, &$finish, $onDelta): void {
            $buffer .= $chunk;
            while (($pos = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $pos));
                $buffer = substr($buffer, $pos + 1);
                if (! str_starts_with($line, 'data:')) {
                    continue;
                }
                $json = json_decode(trim(substr($line, 5)), true);
                if (! is_array($json)) {
                    continue;
                }
                if (! empty($json['usage']) && is_array($json['usage'])) {
                    $usage = $json['usage'];
                }
                if (is_string($json['choices'][0]['finish_reason'] ?? null)) {
                    $finish = $json['choices'][0]['finish_reason'];
                }
                $delta = $json['choices'][0]['delta']['content'] ?? null;
                if (is_string($delta) && $delta !== '') {
                    $content .= $delta;
                    $onDelta($delta);
                }
            }
        };
        $res = SafeHttp::send('POST', self::normalizeUrl($provider['url']) . '/chat/completions',
            array_merge(self::headers($provider), ['Accept: text/event-stream']),
            json_encode(['stream' => true, 'stream_options' => ['include_usage' => true]] + $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $cfg->providerTimeoutSeconds, $cfg->allowPrivateProviderHosts, $parse, 'provider.api_stream');
        if ($res['status'] >= 400) {
            self::decode($res);
        }
        $parse("\n");
        if ($content === '' && $finish === null) {
            // Provider tidak mendukung stream: respons JSON biasa.
            $json = json_decode($res['body'], true);
            $text = is_array($json) ? ($json['choices'][0]['message']['content'] ?? null) : null;
            if (! is_string($text)) {
                throw new ApiException('Provider mengembalikan respons yang tidak dikenali.', 502);
            }
            if ($text !== '') {
                $onDelta($text);
            }

            return ['content' => $text, 'usage' => $json['usage'] ?? null, 'finish_reason' => $json['choices'][0]['finish_reason'] ?? 'stop'];
        }

        return ['content' => $content, 'usage' => $usage, 'finish_reason' => $finish];
    }

    /** Generate gambar via /images/generations. @return array{bytes:string, mime:string, revised_prompt:?string} */
    public static function image(array $provider, string $model, string $prompt, string $size): array
    {
        $json = self::request($provider, 'POST', '/images/generations', ['model' => $model, 'prompt' => $prompt, 'size' => $size, 'n' => 1, 'response_format' => 'b64_json'], 180, 'provider.image');
        $item = $json['data'][0] ?? null;
        if (! is_array($item)) {
            throw new ApiException('Provider tidak mengembalikan gambar.', 502);
        }
        if (! empty($item['b64_json'])) {
            $bytes = base64_decode((string) $item['b64_json'], true);
        } elseif (! empty($item['url'])) {
            $res = SafeHttp::send('GET', (string) $item['url'], [], null, 60, config(ChatAI::class)->allowPrivateProviderHosts, null, 'provider.image_fetch');
            $bytes = $res['status'] < 400 ? $res['body'] : false;
        } else {
            $bytes = false;
        }
        if (! $bytes || strlen($bytes) < 100) {
            throw new ApiException('Data gambar dari provider tidak valid.', 502);
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'application/octet-stream';
        if (! in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            throw new ApiException('Format gambar dari provider tidak didukung (' . $mime . ').', 502);
        }

        return ['bytes' => $bytes, 'mime' => $mime, 'revised_prompt' => $item['revised_prompt'] ?? null];
    }

    /** @return list<string> daftar id model */
    public static function listModels(array $provider): array
    {
        $json = self::request($provider, 'GET', '/models', null, 30, 'provider.models');
        $ids = [];
        foreach ($json['data'] ?? $json['models'] ?? [] as $item) {
            $id = is_array($item) ? ($item['id'] ?? $item['name'] ?? null) : $item;
            if (is_string($id) && $id !== '' && strlen($id) <= 190) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /** @return array{content:string, usage:?array} */
    public static function chat(array $provider, string $model, array $messages, int $maxTokens): array
    {
        $json = self::request($provider, 'POST', '/chat/completions', [
            'model'      => $model,
            'messages'   => $messages,
            'max_tokens' => $maxTokens,
            'stream'     => false,
        ], null, 'provider.chat');
        $content = $json['choices'][0]['message']['content'] ?? null;
        if (is_array($content)) {
            $content = implode("\n", array_map(static fn ($p) => is_array($p) ? ($p['text'] ?? '') : (string) $p, $content));
        }
        if (! is_string($content) || trim($content) === '') {
            throw new ApiException('Provider mengembalikan jawaban kosong.', 502);
        }
        $usage = isset($json['usage']) && is_array($json['usage']) ? $json['usage'] : null;

        return ['content' => $content, 'usage' => $usage];
    }
}
