<?php

namespace App\Controllers;

use App\Libraries\ApiException;
use App\Libraries\ApiKeys;
use App\Libraries\Credit;
use App\Libraries\Metrics;
use App\Libraries\ProviderClient;
use App\Libraries\Quota;
use App\Libraries\Settings;
use App\Libraries\StreamStopped;
use App\Libraries\Util;
use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Config\ChatAI;

/**
 * Layanan API AI OpenAI-compatible.
 *   GET  /v1/models
 *   GET  /v1/models/{id}
 *   POST /v1/chat/completions   (stream & non-stream)
 * Autentikasi: Authorization: Bearer symdig-... (kunci lama mai-... tetap diterima)  ·  Error memakai format OpenAI: {"error":{message,type,code}}.
 */
class V1 extends Controller
{
    private const MAX_BODY = 8 * 1024 * 1024;
    private const MAX_MESSAGES = 500;
    private const IMAGE_DATA_RE = '#^data:image/(png|jpe?g|webp|gif);base64,[A-Za-z0-9+/=\s]+$#';

    private float $start;
    private array $rate = [];

    public function models(): ResponseInterface
    {
        return $this->run('v1.models', function (): ResponseInterface {
            $ctx = $this->auth();

            return $this->json(['object' => 'list', 'data' => array_map([$this, 'modelView'], ApiKeys::allModels($ctx['key']))]);
        });
    }

    public function model(string $id = ''): ResponseInterface
    {
        return $this->run('v1.model', function () use ($id): ResponseInterface {
            $ctx = $this->auth();
            $model = $this->findModel($ctx['key'], urldecode($id), null);

            return $this->json($this->modelView($model));
        });
    }

    public function options(): ResponseInterface
    {
        return $this->cors($this->response->setStatusCode(204));
    }

    public function notFound(): ResponseInterface
    {
        return $this->run('v1.unknown', static function (): never {
            throw new ApiException('Endpoint tidak ditemukan. Endpoint yang tersedia: GET /v1/models, POST /v1/chat/completions, POST /v1/embeddings, POST /v1/images/generations.', 404, ['code' => 'unknown_url']);
        });
    }

    public function chatCompletions(): ResponseInterface
    {
        return $this->run('v1.chat', function (): ResponseInterface {
            $ctx = $this->auth();
            $req = $this->parseBody();
            [$model, $body, $hasImages, $promptChars] = $this->validateRequest($ctx['key'], $req);
            \App\Libraries\Moderation::assert(\App\Libraries\Moderation::lastUserText($body['messages']), 'api', $ctx['user'], (int) $ctx['workspace_id']);
            $stream = ($req['stream'] ?? false) === true;
            $includeUsage = $stream && (($req['stream_options']['include_usage'] ?? false) === true);
            $fallbacks = $this->fallbacksFor($ctx['key'], $model, $hasImages, $req['model']);
            $promptEstimate = (int) ceil($promptChars / 3.5);
            $estimate = $promptEstimate + (int) $body['max_tokens'];
            // Hold saldo = biaya maksimum (harga tertinggi di antara model utama & cadangan × token maksimum).
            $maxIn = max(array_map(static fn ($m) => (float) ($m['price_input'] ?? 0), [$model, ...$fallbacks]));
            $maxOut = max(array_map(static fn ($m) => (float) ($m['price_output'] ?? 0), [$model, ...$fallbacks]));
            $hold = (int) ceil($promptEstimate * 1.2 * $maxIn + (int) $body['max_tokens'] * $maxOut);
            $usageId = ApiKeys::reserve($ctx, $model, $estimate, $hold);

            return $stream
                ? $this->streamCompletion($usageId, $model, $fallbacks, $body, $promptChars, $includeUsage)
                : $this->plainCompletion($usageId, $model, $fallbacks, $body, $promptChars);
        });
    }

    /** POST /v1/embeddings (OpenAI-compatible). Ditagih per token input model embedding. */
    public function embeddings(): ResponseInterface
    {
        return $this->run('v1.embeddings', function (): ResponseInterface {
            $ctx = $this->auth();
            $req = $this->parseBody();
            $model = $this->findModel($ctx['key'], is_string($req['model'] ?? null) && trim($req['model']) !== '' ? trim($req['model']) : 'auto', 'embedding');
            $input = $req['input'] ?? null;
            $list = is_string($input) ? [$input] : $input;
            if (! is_array($list) || $list === [] || ! array_is_list($list) || count($list) > 2048) {
                throw new ApiException('Parameter "input" harus string atau array berisi 1–2048 string.', 400, ['param' => 'input']);
            }
            $chars = 0;
            foreach ($list as $i => $text) {
                if (! is_string($text) || $text === '') {
                    throw new ApiException('input[' . $i . '] harus string yang tidak kosong (array token tidak didukung).', 400, ['param' => 'input']);
                }
                $chars += mb_strlen($text);
            }
            if ($chars > 2_000_000) {
                throw new ApiException('Total input terlalu panjang (maks. 2 juta karakter).', 400, ['param' => 'input']);
            }
            $body = ['model' => $model['upstream'], 'input' => $input];
            if (isset($req['dimensions'])) {
                if (! is_int($req['dimensions']) || $req['dimensions'] < 1 || $req['dimensions'] > 8192) {
                    throw new ApiException('Parameter "dimensions" harus bilangan bulat 1–8192.', 400, ['param' => 'dimensions']);
                }
                $body['dimensions'] = $req['dimensions'];
            }
            if (isset($req['encoding_format'])) {
                if (! in_array($req['encoding_format'], ['float', 'base64'], true)) {
                    throw new ApiException('encoding_format harus float atau base64.', 400, ['param' => 'encoding_format']);
                }
                $body['encoding_format'] = $req['encoding_format'];
            }
            $estimate = (int) ceil($chars / 3.5);
            $usageId = ApiKeys::reserve($ctx, $model, $estimate, (int) ceil($estimate * 1.2 * (float) ($model['price_input'] ?? 0)));
            try {
                $res = ProviderClient::embeddings(self::providerOf($model), $body);
            } catch (\Throwable $e) {
                $this->cancel($usageId);
                if ($e instanceof ApiException && ($e->extra()['upstream_status'] ?? 500) < 500) {
                    throw new ApiException('Permintaan ditolak model: ' . ($e->extra()['upstream_message'] ?? $e->getMessage()), 400, ['code' => 'upstream_invalid_request']);
                }
                throw new ApiException('Model embedding sedang tidak tersedia. Coba lagi beberapa saat.', 502, ['code' => 'upstream_unavailable']);
            }
            $prompt = isset($res['usage']['prompt_tokens']) ? (int) $res['usage']['prompt_tokens'] : $estimate;
            $usage = $this->settle($usageId, $model, ['prompt_tokens' => $prompt, 'completion_tokens' => 0, 'total_tokens' => $prompt]);
            $data = array_map(static fn ($d, $i) => ['object' => 'embedding', 'index' => (int) ($d['index'] ?? $i), 'embedding' => $d['embedding'] ?? []], $res['data'], array_keys($res['data']));

            return $this->json(['object' => 'list', 'data' => $data, 'model' => $model['name'],
                'usage' => ['prompt_tokens' => $usage['prompt_tokens'], 'total_tokens' => $usage['total_tokens'], 'cost_idr' => $usage['cost_idr']]]);
        });
    }

    /** POST /v1/images/generations (OpenAI-compatible, response b64_json). Ditagih per gambar (harga model gambar). */
    public function imagesGenerations(): ResponseInterface
    {
        return $this->run('v1.images', function (): ResponseInterface {
            $ctx = $this->auth();
            $req = $this->parseBody();
            $model = $this->findModel($ctx['key'], is_string($req['model'] ?? null) && trim($req['model']) !== '' ? trim($req['model']) : 'auto', 'image');
            $prompt = $req['prompt'] ?? null;
            if (! is_string($prompt) || trim($prompt) === '' || mb_strlen($prompt) > 4000) {
                throw new ApiException('Parameter "prompt" wajib berupa teks 1–4000 karakter.', 400, ['param' => 'prompt']);
            }
            $n = $req['n'] ?? 1;
            if (! is_int($n) || $n < 1 || $n > 4) {
                throw new ApiException('Parameter "n" harus 1–4.', 400, ['param' => 'n']);
            }
            $size = $req['size'] ?? '1024x1024';
            if (! in_array($size, ['256x256', '512x512', '1024x1024', '1792x1024', '1024x1792', '1536x1024', '1024x1536', 'auto'], true)) {
                throw new ApiException('Ukuran gambar tidak didukung.', 400, ['param' => 'size']);
            }
            if (($req['response_format'] ?? 'b64_json') !== 'b64_json') {
                throw new ApiException('Hanya response_format "b64_json" yang didukung.', 400, ['param' => 'response_format', 'code' => 'unsupported_value']);
            }
            if (! \App\Libraries\Entitlements::feature((int) $ctx['workspace_id'], 'image_generation')['enabled']) {
                throw new ApiException('Paket workspace tidak mencakup pembuatan gambar.', 403, ['code' => 'plan_no_image']);
            }
            \App\Libraries\Moderation::assert($prompt, 'api', $ctx['user'], (int) $ctx['workspace_id']);
            $perImage = (int) round((float) ($model['price_request'] ?? 0) * Credit::MICRO);
            $promptTokens = (int) ceil(mb_strlen($prompt) / 3.5);
            $usageId = ApiKeys::reserve($ctx, $model, $promptTokens, $perImage * $n);
            $images = [];
            try {
                for ($i = 0; $i < $n; $i++) {
                    $images[] = ProviderClient::image(self::providerOf($model), $model['upstream'], $prompt, $size === 'auto' ? '1024x1024' : $size);
                }
            } catch (\Throwable $e) {
                if (! $images) {
                    $this->cancel($usageId);
                    throw $e instanceof ApiException && $e->status() < 500 ? $e : new ApiException('Model gambar sedang tidak tersedia. Coba lagi beberapa saat.', 502, ['code' => 'upstream_unavailable']);
                }
            }
            $count = count($images);
            db_connect()->table('token_usage')->where('id', $usageId)->update(['provider_id' => $model['pid'], 'model_id' => $model['id']]);
            Quota::complete($usageId, ['prompt_tokens' => $promptTokens, 'completion_tokens' => 0, 'total_tokens' => $promptTokens]);
            $upstream = $model['cost_request'] !== null ? (int) round((float) $model['cost_request'] * Credit::MICRO * $count) : null;
            db_connect()->table('token_usage')->where('id', $usageId)->update(['cost_micros' => $perImage * $count, 'upstream_cost_micros' => $upstream]);
            Credit::settle($usageId);
            $this->response->setHeader('X-MyAI-Cost-IDR', (string) round($perImage * $count / Credit::MICRO, 6));

            return $this->json(['created' => time(), 'model' => $model['name'],
                'data' => array_map(static fn ($img) => ['b64_json' => base64_encode($img['bytes'])] + ($img['revised_prompt'] ? ['revised_prompt' => $img['revised_prompt']] : []), $images),
                'usage' => ['images' => $count, 'cost_idr' => round($perImage * $count / Credit::MICRO, 6)]]);
        });
    }

    /* ------------------------------------------------------------------ completions */

    private function plainCompletion(int $usageId, array $model, array $fallbacks, array $body, int $promptChars): ResponseInterface
    {
        try {
            [$result, $model] = $this->callWithFailover($model, $fallbacks, $body, null);
        } catch (\Throwable $e) {
            $this->cancel($usageId);
            throw $e;
        }
        $usage = $this->settle($usageId, $model, $this->finalUsage($result, $promptChars));

        return $this->json([
            'id' => 'chatcmpl-' . bin2hex(random_bytes(12)), 'object' => 'chat.completion', 'created' => time(), 'model' => $model['name'],
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => ($result['content'] === '' && ! empty($result['tool_calls'])) ? null : $result['content']]
                + (! empty($result['tool_calls']) ? ['tool_calls' => $result['tool_calls']] : []), 'finish_reason' => $result['finish_reason'] ?? (! empty($result['tool_calls']) ? 'tool_calls' : 'stop')]],
            'usage' => $usage,
        ]);
    }

    private function streamCompletion(int $usageId, array $model, array $fallbacks, array $body, int $promptChars, bool $includeUsage): ResponseInterface
    {
        $id = 'chatcmpl-' . bin2hex(random_bytes(12));
        $created = time();
        $started = false;
        $name = $model['name'];
        $chunk = static function (array $delta, ?string $finish = null) use ($id, $created, &$name): string {
            return 'data: ' . json_encode(['id' => $id, 'object' => 'chat.completion.chunk', 'created' => $created, 'model' => $name,
                'choices' => [['index' => 0, 'delta' => (object) $delta, 'finish_reason' => $finish]]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n\n";
        };
        // Header SSE baru dikirim saat potongan pertama tiba, sehingga kegagalan sebelum itu tetap menjadi respons JSON biasa.
        $begin = function () use (&$started, $chunk): void {
            if ($started) {
                return;
            }
            $started = true;
            ignore_user_abort(true);
            @set_time_limit(0);
            @ini_set('zlib.output_compression', '0');
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            http_response_code(200);
            header('Content-Type: text/event-stream; charset=utf-8');
            header('Cache-Control: no-store, no-transform');
            header('X-Accel-Buffering: no');
            header('X-Request-ID: ' . Util::correlationId());
            foreach ($this->headerList() as $k => $v) {
                header($k . ': ' . $v);
            }
            echo $chunk(['role' => 'assistant', 'content' => '']);
            @flush();
        };
        $partial = '';
        $stopped = false;
        try {
            [$result, $model] = $this->callWithFailover($model, $fallbacks, $body, function (string $d, array $candidate) use ($begin, $chunk, &$partial, &$name): void {
                $name = $candidate['name'];
                $begin();
                $partial .= $d;
                echo $chunk(['content' => $d]);
                @flush();
                if (connection_aborted()) {
                    throw new StreamStopped('Klien memutus koneksi.');
                }
            }, function (array $toolCalls, array $candidate) use ($begin, $chunk, &$partial, &$name): void {
                $name = $candidate['name'];
                $begin();
                $partial .= json_encode($toolCalls);
                echo $chunk(['tool_calls' => $toolCalls]);
                @flush();
            });
        } catch (StreamStopped) {
            $stopped = true;
            $result = ['content' => $partial, 'usage' => null, 'finish_reason' => 'stop'];
        } catch (\Throwable $e) {
            if (! $started) {
                $this->cancel($usageId);
                throw $e;
            }
            // Gagal di tengah stream: catat yang sudah terkirim, kirim event error lalu tutup.
            $this->settle($usageId, $model, $this->finalUsage(['content' => $partial, 'usage' => null], $promptChars));
            [$status, $err] = $this->errorBody($e);
            echo 'data: ' . json_encode($err, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\ndata: [DONE]\n\n";
            @flush();
            Metrics::record('v1.chat', $status, (microtime(true) - $this->start) * 1000);

            return $this->response->setStatusCode(200)->setBody('');
        }
        $usage = $this->settle($usageId, $model, $this->finalUsage($result, $promptChars));
        if ($stopped) {
            return $this->response->setStatusCode(200)->setBody('');
        }
        $begin();
        $name = $model['name'];
        echo $chunk([], $result['finish_reason'] ?? 'stop');
        if ($includeUsage) {
            echo 'data: ' . json_encode(['id' => $id, 'object' => 'chat.completion.chunk', 'created' => $created, 'model' => $name, 'choices' => [], 'usage' => $usage]) . "\n\n";
        }
        echo "data: [DONE]\n\n";
        @flush();

        return $this->response->setStatusCode(200)->setBody('');
    }

    /**
     * Model utama lalu cadangan. Beralih hanya bila belum ada teks terkirim dan galatnya dapat dicoba ulang
     * (jaringan, HTTP 5xx / 429 upstream). Galat validasi upstream (4xx) diteruskan sebagai 400.
     * @return array{0:array, 1:array} [hasil, model yang dipakai]
     */
    private function callWithFailover(array $model, array $fallbacks, array $body, ?callable $onDelta, ?callable $onToolDelta = null): array
    {
        $candidates = array_merge([$model], $fallbacks);
        foreach ($candidates as $i => $candidate) {
            $sent = false;
            try {
                $result = ProviderClient::completion(self::providerOf($candidate), ['model' => $candidate['upstream']] + $body,
                    $onDelta ? static function (string $d) use ($onDelta, $candidate, &$sent): void {
                        $sent = true;
                        $onDelta($d, $candidate);
                    } : null,
                    $onToolDelta ? static function (array $tc) use ($onToolDelta, $candidate, &$sent): void {
                        $sent = true;
                        $onToolDelta($tc, $candidate);
                    } : null);
                db_connect()->table('providers')->where('id', $candidate['pid'])->update(['last_status' => 'ok', 'last_error' => null, 'last_checked_at' => Util::now()]);

                return [$result, $candidate];
            } catch (StreamStopped $e) {
                throw $e;
            } catch (\Throwable $e) {
                $upstream = $e instanceof ApiException ? ($e->extra()['upstream_status'] ?? null) : null;
                if ($upstream !== null && $upstream >= 400 && $upstream < 500 && ! in_array($upstream, [401, 403, 408, 429], true)) {
                    throw new ApiException('Permintaan ditolak model: ' . ($e->extra()['upstream_message'] ?? 'parameter tidak valid') . '.', 400, ['code' => 'upstream_invalid_request']);
                }
                db_connect()->table('providers')->where('id', $candidate['pid'])->update(['last_status' => 'error', 'last_error' => mb_substr($e->getMessage(), 0, 255), 'last_checked_at' => Util::now()]);
                if ($sent || ! isset($candidates[$i + 1])) {
                    log_message('error', '[v1] {cid} model {m} gagal: {err}', ['cid' => Util::correlationId(), 'm' => $candidate['name'], 'err' => $e->getMessage()]);
                    throw new ApiException('Model sedang tidak tersedia. Coba lagi beberapa saat.', 502, ['code' => 'upstream_unavailable']);
                }
                log_message('warning', '[v1] model {m} gagal, beralih ke cadangan: {err}', ['m' => $candidate['name'], 'err' => $e->getMessage()]);
            }
        }
        throw new ApiException('Tidak ada model yang tersedia.', 503);
    }

    private function fallbacksFor(array $key, array $model, bool $hasImages, string $requested): array
    {
        $allowed = ApiKeys::allowedIds($key);
        $rows = db_connect()->table('models m')->select('m.*, p.name AS provider_name, p.url, p.api_key_enc, p.id AS pid')
            ->join('providers p', 'p.id = m.provider_id')->where(['m.active' => 1, 'p.active' => 1, 'm.kind' => $model['kind'] ?? 'chat'])
            ->where('m.fallback_order IS NOT NULL', null, false)->where('m.id !=', $model['id'])->orderBy('m.fallback_order')->limit(3)->get()->getResultArray();

        $credit = Credit::mode() === 'credit';

        return array_values(array_filter($rows, static fn ($fb) => (! $hasImages || ! empty($fb['vision_enabled'])) && ($allowed === null || in_array((int) $fb['id'], $allowed, true))
            && (! $credit || Credit::priced($fb))));
    }

    /** Usage aktual dari provider; bila tidak tersedia (mis. klien memutus stream) diperkirakan dari jumlah karakter. */
    private function finalUsage(array $result, int $promptChars): array
    {
        $u = is_array($result['usage'] ?? null) ? $result['usage'] : [];
        $prompt = isset($u['prompt_tokens']) ? (int) $u['prompt_tokens'] : (int) ceil($promptChars / 3.5);
        $completion = isset($u['completion_tokens']) ? (int) $u['completion_tokens']
            : (int) ceil((mb_strlen((string) ($result['content'] ?? '')) + (empty($result['tool_calls']) ? 0 : mb_strlen((string) json_encode($result['tool_calls'])))) / 3.5);

        return ['prompt_tokens' => $prompt, 'completion_tokens' => $completion, 'total_tokens' => isset($u['total_tokens']) ? (int) $u['total_tokens'] : $prompt + $completion];
    }

    /** Catat usage aktual, hitung biaya per token model yang dipakai, lalu selesaikan hold saldo. @return array usage + cost_idr */
    private function settle(int $usageId, array $model, array $usage): array
    {
        db_connect()->table('token_usage')->where('id', $usageId)->update(['provider_id' => $model['pid'], 'model_id' => $model['id']]);
        Quota::complete($usageId, $usage);
        Credit::settle($usageId);
        $cost = (int) (db_connect()->table('token_usage')->select('cost_micros')->where('id', $usageId)->get()->getRow()->cost_micros ?? 0);
        if (! headers_sent()) {
            $this->response->setHeader('X-MyAI-Cost-IDR', (string) round($cost / Credit::MICRO, 6));
        }

        return $usage + ['cost_idr' => round($cost / Credit::MICRO, 6)];
    }

    private function cancel(int $usageId): void
    {
        Quota::cancel($usageId);
        Credit::release($usageId);
    }

    /* ------------------------------------------------------------------ validasi */

    private function parseBody(): array
    {
        $raw = (string) $this->request->getBody();
        if (strlen($raw) > self::MAX_BODY) {
            throw new ApiException('Body permintaan terlalu besar (maks 8 MB).', 413, ['code' => 'request_too_large']);
        }
        $json = json_decode($raw, true);
        if (! is_array($json) || array_is_list($json) && $json !== []) {
            throw new ApiException('Body harus JSON object.', 400, ['code' => 'invalid_json']);
        }

        return $json;
    }

    /** @return array{0:array, 1:array, 2:bool, 3:int} [model, body untuk upstream, ada gambar, jumlah karakter prompt] */
    private function validateRequest(array $key, array $req): array
    {
        if (! is_string($req['model'] ?? null) || trim($req['model']) === '') {
            throw new ApiException('Parameter "model" wajib diisi (lihat GET /v1/models).', 400, ['param' => 'model', 'code' => 'missing_model']);
        }
        $model = $this->findModel($key, trim($req['model']));
        [$tools, $toolChars] = $this->validateTools($req);
        if (isset($req['n']) && (int) $req['n'] !== 1) {
            throw new ApiException('Parameter "n" hanya mendukung nilai 1.', 400, ['param' => 'n', 'code' => 'unsupported_value']);
        }
        if (isset($req['stream']) && ! is_bool($req['stream'])) {
            throw new ApiException('Parameter "stream" harus boolean.', 400, ['param' => 'stream']);
        }
        $messages = $req['messages'] ?? null;
        if (! is_array($messages) || $messages === [] || ! array_is_list($messages)) {
            throw new ApiException('Parameter "messages" wajib berupa array yang tidak kosong.', 400, ['param' => 'messages']);
        }
        if (count($messages) > self::MAX_MESSAGES) {
            throw new ApiException('Maksimal ' . self::MAX_MESSAGES . ' pesan per permintaan.', 400, ['param' => 'messages']);
        }
        $clean = [];
        $chars = 0;
        $hasImages = false;
        foreach ($messages as $i => $m) {
            $param = 'messages[' . $i . ']';
            if (! is_array($m)) {
                throw new ApiException($param . ' harus object.', 400, ['param' => $param]);
            }
            $role = $m['role'] ?? null;
            $role = $role === 'developer' ? 'system' : $role;
            if (! in_array($role, ['system', 'user', 'assistant', 'tool'], true)) {
                throw new ApiException($param . '.role harus system, developer, user, assistant, atau tool.', 400, ['param' => $param . '.role']);
            }
            $content = $m['content'] ?? null;
            $extra = [];
            if ($role === 'tool') {
                if (! is_string($m['tool_call_id'] ?? null) || $m['tool_call_id'] === '' || strlen($m['tool_call_id']) > 128) {
                    throw new ApiException($param . '.tool_call_id wajib diisi untuk role tool.', 400, ['param' => $param . '.tool_call_id']);
                }
                $extra['tool_call_id'] = $m['tool_call_id'];
            }
            if ($role === 'assistant' && ! empty($m['tool_calls'])) {
                $extra['tool_calls'] = $this->validateToolCalls($m['tool_calls'], $param);
                $chars += mb_strlen(json_encode($extra['tool_calls']));
                if ($content === null || $content === '') {
                    $clean[] = ['role' => 'assistant', 'content' => null] + $extra;
                    continue;
                }
            }
            if (is_string($content)) {
                $chars += mb_strlen($content);
            } elseif (is_array($content) && array_is_list($content) && $content !== []) {
                $parts = [];
                foreach ($content as $j => $part) {
                    $type = is_array($part) ? ($part['type'] ?? null) : null;
                    if ($type === 'text' && is_string($part['text'] ?? null)) {
                        $parts[] = ['type' => 'text', 'text' => $part['text']];
                        $chars += mb_strlen($part['text']);
                    } elseif ($type === 'image_url' && $role === 'user') {
                        $url = is_array($part['image_url'] ?? null) ? ($part['image_url']['url'] ?? null) : ($part['image_url'] ?? null);
                        if (! is_string($url) || ! (preg_match(self::IMAGE_DATA_RE, $url) || (str_starts_with($url, 'https://') && strlen($url) <= 2048 && filter_var($url, FILTER_VALIDATE_URL)))) {
                            throw new ApiException($param . '.content[' . $j . '].image_url harus URL https:// atau data:image/...;base64.', 400, ['param' => $param . '.content']);
                        }
                        $detail = $part['image_url']['detail'] ?? null;
                        $parts[] = ['type' => 'image_url', 'image_url' => ['url' => $url] + (in_array($detail, ['auto', 'low', 'high'], true) ? ['detail' => $detail] : [])];
                        $hasImages = true;
                        $chars += 3000; // perkiraan token gambar untuk reservasi kuota
                    } else {
                        throw new ApiException($param . '.content[' . $j . '] tipe tidak didukung (gunakan text atau image_url).', 400, ['param' => $param . '.content']);
                    }
                }
                $content = $parts;
            } else {
                throw new ApiException($param . '.content harus string atau array bagian konten.', 400, ['param' => $param . '.content']);
            }
            $clean[] = ['role' => $role, 'content' => $content] + $extra;
        }
        if ($hasImages && empty($model['vision_enabled'])) {
            throw new ApiException('Model "' . $model['name'] . '" tidak mendukung input gambar.', 400, ['param' => 'messages', 'code' => 'model_not_vision']);
        }

        $cap = max(16, min((int) Settings::get('api.max_output_tokens'), 128000));
        $max = $req['max_completion_tokens'] ?? $req['max_tokens'] ?? null;
        if ($max !== null && (! is_int($max) || $max < 1)) {
            throw new ApiException('max_tokens harus bilangan bulat positif.', 400, ['param' => 'max_tokens']);
        }
        $body = ['messages' => $clean, 'max_tokens' => $max === null ? min($cap, config(ChatAI::class)->chatMaxOutputTokens) : min($max, $cap)] + $tools;
        $chars += $toolChars;
        $ranges = ['temperature' => [0, 2], 'top_p' => [0, 1], 'presence_penalty' => [-2, 2], 'frequency_penalty' => [-2, 2]];
        foreach ($ranges as $p => [$lo, $hi]) {
            if (array_key_exists($p, $req) && $req[$p] !== null) {
                if (! is_int($req[$p]) && ! is_float($req[$p]) || $req[$p] < $lo || $req[$p] > $hi) {
                    throw new ApiException('Parameter "' . $p . '" harus angka ' . $lo . '–' . $hi . '.', 400, ['param' => $p]);
                }
                $body[$p] = $req[$p];
            }
        }
        if (isset($req['seed'])) {
            if (! is_int($req['seed'])) {
                throw new ApiException('Parameter "seed" harus bilangan bulat.', 400, ['param' => 'seed']);
            }
            $body['seed'] = $req['seed'];
        }
        if (isset($req['stop'])) {
            $stop = is_string($req['stop']) ? [$req['stop']] : $req['stop'];
            if (! is_array($stop) || count($stop) > 4 || array_filter($stop, static fn ($s) => ! is_string($s) || $s === '' || strlen($s) > 200)) {
                throw new ApiException('Parameter "stop" harus string atau maksimal 4 string.', 400, ['param' => 'stop']);
            }
            $body['stop'] = array_values($stop);
        }
        if (isset($req['response_format'])) {
            $rf = $req['response_format'];
            if (! is_array($rf) || ! in_array($rf['type'] ?? null, ['text', 'json_object', 'json_schema'], true)) {
                throw new ApiException('response_format.type harus text, json_object, atau json_schema.', 400, ['param' => 'response_format']);
            }
            $body['response_format'] = $rf;
        }

        return [$model, $body, $hasImages, $chars];
    }

    /**
     * Function calling (OpenAI-compatible): tools, tool_choice, parallel_tool_calls; juga bentuk lama functions/function_call.
     * @return array{0:array, 1:int} [parameter untuk upstream, jumlah karakter definisi tool]
     */
    private function validateTools(array $req): array
    {
        $tools = $req['tools'] ?? null;
        $choice = $req['tool_choice'] ?? null;
        if ($tools === null && ! empty($req['functions'])) {
            if (! is_array($req['functions']) || ! array_is_list($req['functions'])) {
                throw new ApiException('Parameter "functions" harus array.', 400, ['param' => 'functions']);
            }
            $tools = array_map(static fn ($f) => ['type' => 'function', 'function' => $f], $req['functions']);
            $fc = $req['function_call'] ?? null;
            $choice = is_array($fc) ? ['type' => 'function', 'function' => ['name' => (string) ($fc['name'] ?? '')]] : $fc;
        }
        if ($tools === null || $tools === []) {
            return [[], 0];
        }
        if (! is_array($tools) || ! array_is_list($tools) || count($tools) > 128) {
            throw new ApiException('Parameter "tools" harus array berisi maksimal 128 tool.', 400, ['param' => 'tools']);
        }
        $names = [];
        foreach ($tools as $i => $t) {
            $fn = is_array($t) ? ($t['function'] ?? null) : null;
            if (($t['type'] ?? null) !== 'function' || ! is_array($fn)) {
                throw new ApiException('tools[' . $i . '] harus {"type":"function","function":{...}}.', 400, ['param' => 'tools[' . $i . ']']);
            }
            if (! is_string($fn['name'] ?? null) || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $fn['name'])) {
                throw new ApiException('tools[' . $i . '].function.name wajib: huruf, angka, _ atau -, maks. 64 karakter.', 400, ['param' => 'tools[' . $i . '].function.name']);
            }
            if (isset($fn['parameters']) && ! is_array($fn['parameters'])) {
                throw new ApiException('tools[' . $i . '].function.parameters harus JSON Schema object.', 400, ['param' => 'tools[' . $i . '].function.parameters']);
            }
            $names[] = $fn['name'];
        }
        $out = ['tools' => $tools];
        if ($choice !== null) {
            $named = is_array($choice) ? ($choice['function']['name'] ?? null) : null;
            if (! (is_string($choice) && in_array($choice, ['none', 'auto', 'required'], true)) && ! (is_array($choice) && ($choice['type'] ?? null) === 'function' && in_array($named, $names, true))) {
                throw new ApiException('tool_choice harus none, auto, required, atau {"type":"function","function":{"name":...}} dengan nama tool yang ada.', 400, ['param' => 'tool_choice']);
            }
            $out['tool_choice'] = $choice;
        }
        if (isset($req['parallel_tool_calls'])) {
            if (! is_bool($req['parallel_tool_calls'])) {
                throw new ApiException('parallel_tool_calls harus boolean.', 400, ['param' => 'parallel_tool_calls']);
            }
            $out['parallel_tool_calls'] = $req['parallel_tool_calls'];
        }

        return [$out, mb_strlen((string) json_encode($tools))];
    }

    private function validateToolCalls(mixed $calls, string $param): array
    {
        if (! is_array($calls) || ! array_is_list($calls) || count($calls) > 128) {
            throw new ApiException($param . '.tool_calls harus array.', 400, ['param' => $param . '.tool_calls']);
        }
        $out = [];
        foreach ($calls as $j => $c) {
            $fn = is_array($c) ? ($c['function'] ?? null) : null;
            if (! is_string($c['id'] ?? null) || ! is_array($fn) || ! is_string($fn['name'] ?? null) || ! is_string($fn['arguments'] ?? '')) {
                throw new ApiException($param . '.tool_calls[' . $j . '] harus berisi id, function.name, dan function.arguments (string JSON).', 400, ['param' => $param . '.tool_calls']);
            }
            $out[] = ['id' => $c['id'], 'type' => 'function', 'function' => ['name' => $fn['name'], 'arguments' => (string) ($fn['arguments'] ?? '')]];
        }

        return $out;
    }

    private function findModel(array $key, string $id, ?string $kind = 'chat'): array
    {
        $models = ApiKeys::models($key, $kind);
        if (in_array(strtolower($id), ['auto', 'default'], true)) {
            foreach ($models as $m) {
                if ((int) $m['is_default'] === 1) {
                    return $m;
                }
            }
            if ($models) {
                return $models[0];
            }
        }
        foreach ($models as $m) {
            if (strcasecmp($m['name'], $id) === 0) {
                return $m;
            }
        }
        if ($kind !== null) {
            foreach (ApiKeys::models($key, null) as $m) {
                if (strcasecmp($m['name'], $id) === 0) {
                    $where = ['chat' => 'POST /v1/chat/completions', 'embedding' => 'POST /v1/embeddings', 'image' => 'POST /v1/images/generations'][$m['kind']] ?? '';
                    throw new ApiException('Model "' . $m['name'] . '" berjenis ' . $m['kind'] . '; pakai ' . $where . '.', 400, ['param' => 'model', 'code' => 'model_wrong_type']);
                }
            }
        }
        throw new ApiException('Model "' . mb_substr($id, 0, 100) . '" tidak ditemukan atau tidak diizinkan untuk API key ini.', 404, ['param' => 'model', 'code' => 'model_not_found']);
    }

    private function modelView(array $m): array
    {
        return ['id' => $m['name'], 'object' => 'model', 'created' => $m['synced_at'] ? strtotime($m['synced_at'] . ' UTC') : 0, 'owned_by' => 'myai',
            'type' => $m['kind'] ?? 'chat', 'capabilities' => ['vision' => (bool) $m['vision_enabled'], 'tools' => ($m['kind'] ?? 'chat') === 'chat'],
            'default' => (bool) $m['is_default'], 'pricing' => Credit::priceView($m)];
    }

    private static function providerOf(array $model): array
    {
        return ['id' => $model['pid'], 'name' => $model['provider_name'], 'url' => $model['url'], 'api_key_enc' => $model['api_key_enc']];
    }

    /* ------------------------------------------------------------------ infrastruktur */

    private function auth(): array
    {
        $ctx = ApiKeys::authenticate($this->request->getHeaderLine('Authorization'));
        $this->rate = ApiKeys::throttle($ctx['key']);

        return $ctx;
    }

    private function run(string $metric, callable $fn): ResponseInterface
    {
        $this->start = microtime(true);
        try {
            $res = $fn();
            if (! headers_sent()) {
                Metrics::record($metric, $res->getStatusCode(), (microtime(true) - $this->start) * 1000);
            }

            return $this->cors($res);
        } catch (\Throwable $e) {
            [$status, $body] = $this->errorBody($e);
            Metrics::record($metric, $status, (microtime(true) - $this->start) * 1000);
            $res = $this->json($body, $status);
            if ($e instanceof ApiException && isset($e->extra()['retry_after'])) {
                $res->setHeader('Retry-After', (string) $e->extra()['retry_after']);
            }
            if ($status === 401) {
                $res->setHeader('WWW-Authenticate', 'Bearer');
            }

            return $this->cors($res);
        }
    }

    /** @return array{0:int, 1:array} */
    private function errorBody(\Throwable $e): array
    {
        if (! $e instanceof ApiException) {
            log_message('error', '[v1] {cid}: {msg} @ {file}:{line}', ['cid' => Util::correlationId(), 'msg' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()]);

            return [500, ['error' => ['message' => 'Terjadi kesalahan pada server. Kode referensi: ' . Util::correlationId(), 'type' => 'api_error', 'param' => null, 'code' => 'internal_error']]];
        }
        $status = $e->status();
        $extra = $e->extra();
        $type = match (true) {
            $status === 401 => 'authentication_error',
            $status === 403 => 'permission_error',
            $status === 404 => 'not_found_error',
            $status === 429 && ($extra['code'] ?? '') === 'insufficient_quota' => 'insufficient_quota',
            $status === 429 => 'rate_limit_error',
            $status >= 500 => 'api_error',
            default => 'invalid_request_error',
        };

        return [$status, ['error' => ['message' => $e->getMessage(), 'type' => $type, 'param' => $extra['param'] ?? null, 'code' => $extra['code'] ?? ($status === 429 ? 'rate_limit_exceeded' : null)]]];
    }

    private function headerList(): array
    {
        $h = ['X-Request-ID' => Util::correlationId()];
        if ($this->rate) {
            $h += ['X-RateLimit-Limit-Requests' => (string) $this->rate['limit'], 'X-RateLimit-Remaining-Requests' => (string) $this->rate['remaining'], 'X-RateLimit-Reset-Requests' => $this->rate['reset'] . 's'];
        }

        return $h;
    }

    private function json(array $body, int $status = 200): ResponseInterface
    {
        $res = $this->response->setStatusCode($status)->setContentType('application/json', 'utf-8')->setHeader('Cache-Control', 'no-store')
            ->setBody(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        foreach ($this->headerList() as $k => $v) {
            $res->setHeader($k, $v);
        }

        return $res;
    }

    /** CORS terbuka aman: autentikasi memakai header Bearer (bukan cookie), jadi tidak ada kredensial ambient. */
    private function cors(ResponseInterface $res): ResponseInterface
    {
        if (headers_sent()) {
            return $res;
        }

        return $res->setHeader('Access-Control-Allow-Origin', '*')
            ->setHeader('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
            ->setHeader('Access-Control-Allow-Headers', 'Authorization, Content-Type')
            ->setHeader('Access-Control-Expose-Headers', 'X-Request-ID, X-RateLimit-Limit-Requests, X-RateLimit-Remaining-Requests, X-RateLimit-Reset-Requests, Retry-After')
            ->setHeader('Access-Control-Max-Age', '600');
    }
}
