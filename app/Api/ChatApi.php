<?php

namespace App\Api;

use App\Libraries\ApiException;
use App\Libraries\AttachmentService;
use App\Libraries\Audit;
use App\Libraries\DocumentService;
use App\Libraries\Entitlements;
use App\Libraries\ProviderClient;
use App\Libraries\Quota;
use App\Libraries\Research;
use App\Libraries\Settings;
use App\Libraries\Skills;
use App\Libraries\RateLimiter;
use App\Libraries\Util;
use CodeIgniter\HTTP\ResponseInterface;
use Config\ChatAI;

/** Percakapan, chat ke provider, lampiran, dokumen, berbagi. */
class ChatApi extends BaseApi
{
    private const PAGE = 50;

    /** Hapus file fisik lampiran & dokumen milik user (dipakai saat hapus akun). */
    public static function deleteUserFiles(int $userId): void
    {
        $cfg = config(ChatAI::class);
        $db = db_connect();
        foreach ($db->table('attachments')->select('stored_name')->where('user_id', $userId)->get()->getResultArray() as $r) {
            @unlink($cfg->attachmentPath . '/' . basename($r['stored_name']));
        }
        foreach ($db->table('generated_documents')->select('stored_name')->where('user_id', $userId)->get()->getResultArray() as $r) {
            @unlink($cfg->documentPath . '/' . basename($r['stored_name']));
        }
    }

    private static function deleteConversationFiles(int $conversationId): void
    {
        $cfg = config(ChatAI::class);
        $db = db_connect();
        $att = $db->table('attachments a')->select('a.stored_name')->join('messages m', 'm.id = a.message_id')->where('m.conversation_id', $conversationId)->get()->getResultArray();
        foreach ($att as $r) {
            @unlink($cfg->attachmentPath . '/' . basename($r['stored_name']));
        }
        $docs = $db->table('generated_documents d')->select('d.stored_name')->join('messages m', 'm.id = d.message_id')->where('m.conversation_id', $conversationId)->get()->getResultArray();
        foreach ($docs as $r) {
            @unlink($cfg->documentPath . '/' . basename($r['stored_name']));
        }
    }

    /** Percakapan milik user (berdasarkan uuid atau id). */
    private function conversation(array $user, bool $required = true): ?array
    {
        $uuid = $this->input['uuid'] ?? null;
        $builder = $this->db->table('conversations')->where('user_id', $user['id']);
        if ($uuid !== null && $uuid !== '') {
            if (! Util::isUuid($uuid)) {
                throw new ApiException('Percakapan tidak ditemukan.', 404);
            }
            $builder->where('uuid', strtolower((string) $uuid));
        } elseif ($this->int('id')) {
            $builder->where('id', $this->int('id'));
        } elseif ($required) {
            throw new ApiException('Percakapan tidak ditemukan.', 404);
        } else {
            return null;
        }
        $conv = $builder->get()->getRowArray();
        if (! $conv && $required) {
            throw new ApiException('Percakapan tidak ditemukan.', 404);
        }

        return $conv ?: null;
    }

    public function list(): array
    {
        $user = $this->user();
        $ws = $this->workspace();
        $offset = max(0, (int) $this->int('offset', 0));
        $builder = $this->db->table('conversations')->select('id, uuid, title, pinned, archived, updated_at')
            ->where('user_id', $user['id'])->where('workspace_id', $ws['id']);
        $q = trim($this->str('q', 100));
        if ($q !== '') {
            $builder->like('title', $q);
        }
        $rows = $builder->orderBy('pinned', 'DESC')->orderBy('updated_at', 'DESC')->orderBy('id', 'DESC')
            ->limit(self::PAGE + 1, $offset)->get()->getResultArray();
        $more = count($rows) > self::PAGE;
        $rows = array_slice($rows, 0, self::PAGE);
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['pinned'] = (int) $r['pinned'];
            $r['archived'] = (int) $r['archived'];
        }

        return ['conversations' => $rows, 'has_more' => $more, 'next_offset' => $more ? $offset + self::PAGE : null];
    }

    public function messages(): array
    {
        $user = $this->user();
        $conv = $this->conversation($user);
        $messages = $this->db->table('messages')->select('id, role, content, skill_code, meta_json, created_at')->where('conversation_id', $conv['id'])->orderBy('id')->get()->getResultArray();
        $attachments = $this->db->table('attachments a')->select('a.message_id, a.original_name AS name, a.size, a.kind')
            ->join('messages m', 'm.id = a.message_id')->where('m.conversation_id', $conv['id'])->orderBy('a.id')->get()->getResultArray();
        $documents = $this->db->table('generated_documents d')->select('d.message_id, d.name, d.kind, d.size')
            ->join('messages m', 'm.id = d.message_id')->where('m.conversation_id', $conv['id'])->get()->getResultArray();
        $share = $this->db->table('conversation_shares')->select('expires_at')->where(['conversation_id' => $conv['id'], 'revoked_at' => null])
            ->where('expires_at >', Util::now())->orderBy('id', 'DESC')->get()->getRowArray();
        foreach ($messages as &$m) {
            $m['id'] = (int) $m['id'];
            $meta = $m['meta_json'] ? json_decode($m['meta_json'], true) : null;
            $m['sources'] = $meta['sources'] ?? [];
            $m['skill'] = $m['skill_code'];
            unset($m['meta_json'], $m['skill_code']);
        }
        foreach ($attachments as &$a) {
            $a['message_id'] = (int) $a['message_id'];
            $a['size'] = (int) $a['size'];
        }
        foreach ($documents as &$d) {
            $d['message_id'] = (int) $d['message_id'];
        }

        return [
            'conversation' => ['id' => (int) $conv['id'], 'uuid' => $conv['uuid'], 'title' => $conv['title'], 'pinned' => (int) $conv['pinned'], 'archived' => (int) $conv['archived'], 'shared_until' => $share['expires_at'] ?? null],
            'messages' => $messages, 'attachments' => $attachments, 'documents' => $documents,
        ];
    }

    public function delete(): array
    {
        $user = $this->user();
        $conv = $this->conversation($user);
        self::deleteConversationFiles((int) $conv['id']);
        $this->db->table('conversations')->where('id', $conv['id'])->delete();

        return ['ok' => true];
    }

    public function conversationUpdate(): array
    {
        $user = $this->user();
        $conv = $this->conversation($user);
        $data = [];
        if (array_key_exists('title', $this->input)) {
            $title = Util::title($this->str('title', 500), 190);
            if ($title === '') {
                throw new ApiException('Judul tidak boleh kosong.', 422);
            }
            $data['title'] = $title;
        }
        foreach (['pinned', 'archived'] as $flag) {
            $value = $this->bool($flag);
            if ($value !== null) {
                $data[$flag] = $value ? 1 : 0;
            }
        }
        if (! $data) {
            throw new ApiException('Tidak ada perubahan.', 422);
        }
        $this->db->table('conversations')->where('id', $conv['id'])->update($data);

        return ['ok' => true, 'conversation' => array_merge(['uuid' => $conv['uuid']], $data)];
    }

    public function shareCreate(): array
    {
        $user = $this->user();
        $conv = $this->conversation($user);
        RateLimiter::hit('share', (string) $user['id']);
        $wsId = (int) ($conv['workspace_id'] ?: $this->workspace()['id']);
        Entitlements::assert($wsId, 'conversation_share', 0, 0, 'Berbagi percakapan');
        $max = config(ChatAI::class)->shareMaxTtl;
        $ttl = (int) $this->int('ttl_seconds', 7 * 86400);
        if ($ttl < 300 || $ttl > $max) {
            throw new ApiException('Masa berlaku tautan harus 5 menit–' . intdiv($max, 86400) . ' hari.', 422);
        }
        $messages = $this->db->table('messages')->select('role, content, created_at')->where('conversation_id', $conv['id'])->orderBy('id')->get()->getResultArray();
        if (! $messages) {
            throw new ApiException('Percakapan masih kosong.', 422);
        }
        $token = Util::token(24);
        $expires = time() + $ttl;
        $this->db->table('conversation_shares')->where(['conversation_id' => $conv['id'], 'revoked_at' => null])->update(['revoked_at' => Util::now()]);
        $this->db->table('conversation_shares')->insert([
            'conversation_id' => $conv['id'], 'token_hash' => Util::hash($token),
            'snapshot_json' => json_encode(['title' => $conv['title'], 'messages' => $messages], JSON_UNESCAPED_UNICODE),
            'expires_at' => gmdate('Y-m-d H:i:s', $expires), 'created_by' => $user['id'], 'created_at' => Util::now(),
        ]);
        Audit::log((int) $user['id'], 'conversation.share_create', 'conversation', (int) $conv['id'], ['ttl_seconds' => $ttl]);

        return ['share' => ['url' => rtrim(base_url(), '/') . '/s/' . $token, 'expires_at' => $expires]];
    }

    public function shareRevoke(): array
    {
        $user = $this->user();
        $conv = $this->conversation($user);
        $n = $this->db->table('conversation_shares')->where(['conversation_id' => $conv['id'], 'revoked_at' => null])->update(['revoked_at' => Util::now()]);
        Audit::log((int) $user['id'], 'conversation.share_revoke', 'conversation', (int) $conv['id']);

        return ['ok' => true, 'revoked' => $this->db->affectedRows()];
    }

    public function attachmentUpload(): array
    {
        $user = $this->user();
        RateLimiter::hit('upload', (string) $user['id']);
        $files = $this->request->getFileMultiple('files') ?: [];
        if (! $files && ($single = $this->request->getFile('files'))) {
            $files = [$single];
        }
        if (count($files) !== 1) {
            throw new ApiException('Unggah tepat satu file per permintaan.', 422);
        }

        return ['attachments' => [AttachmentService::store($user, (int) $this->workspace()['id'], $files[0])]];
    }

    public function documentDownload(): ResponseInterface
    {
        $user = $this->user();
        $doc = $this->db->table('generated_documents d')->select('d.*')
            ->join('messages m', 'm.id = d.message_id')->join('conversations c', 'c.id = m.conversation_id')
            ->where('d.message_id', (int) $this->int('message_id'))->where('c.user_id', $user['id'])->get()->getRowArray();
        $path = $doc ? config(ChatAI::class)->documentPath . '/' . basename($doc['stored_name']) : null;
        if (! $doc || ! is_file($path)) {
            throw new ApiException('Dokumen tidak ditemukan.', 404);
        }

        return service('response')->setHeader('Content-Type', $doc['mime'])
            ->setHeader('Content-Disposition', 'attachment; filename="' . $doc['name'] . '"')
            ->setHeader('Content-Length', (string) filesize($path))
            ->setHeader('Cache-Control', 'private, no-store')
            ->setBody((string) file_get_contents($path));
    }

    public function tokenStatus(): array
    {
        return Quota::status($this->user());
    }

    /** Daftar skill aktif untuk composer. */
    public function skills(): array
    {
        $this->user();
        $rows = $this->db->table('skills')->where('active', 1)->orderBy('sort_order')->get()->getResultArray();

        return ['skills' => array_map([Skills::class, 'publicView'], $rows), 'research_live' => Research::configured(), 'image_ready' => Settings::get('image.model') !== ''];
    }

    public function chat(): array
    {
        $ctx = $this->prepare();

        return $this->execute($ctx, null);
    }

    /**
     * Streaming SSE. Event: meta {uuid,id}, delta {t}, status {text}, done {...hasil chat}, error {error}.
     * Error validasi sebelum stream dimulai dikembalikan sebagai JSON biasa oleh Dispatcher.
     */
    public function chatStream(): ResponseInterface
    {
        $ctx = $this->prepare();
        session_write_close(); // jangan kunci sesi selama stream berlangsung
        @set_time_limit(0);
        @ini_set('zlib.output_compression', '0');
        @ini_set('output_buffering', '0');
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-store, no-transform');
        header('X-Accel-Buffering: no');
        header('X-Content-Type-Options: nosniff');
        header('X-Correlation-ID: ' . Util::correlationId());
        $send = static function (string $event, array $data): void {
            echo 'event: ' . $event . "\n" . 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n\n";
            @flush();
        };
        echo ': ' . str_repeat(' ', 2048) . "\n\n"; // dorong buffer proxy
        @flush();
        try {
            $result = $this->execute($ctx, static function (string $type, $payload) use ($send): void {
                $type === 'delta' ? $send('delta', ['t' => $payload]) : $send($type, is_array($payload) ? $payload : ['text' => (string) $payload]);
            });
            $send('done', $result);
        } catch (ApiException $e) {
            $send('error', ['error' => $e->getMessage(), 'status' => $e->status()] + $e->extra());
        } catch (\Throwable $e) {
            log_message('error', '[chat_stream] {cid}: {msg}', ['cid' => Util::correlationId(), 'msg' => $e->getMessage()]);
            $send('error', ['error' => 'Terjadi kesalahan pada server. Kode referensi: ' . Util::correlationId(), 'status' => 500]);
        }

        return service('response')->setStatusCode(200)->setBody('');
    }

    /** Validasi, entitlement, skill, susun prompt, reservasi kuota. */
    private function prepare(): array
    {
        $cfg = config(ChatAI::class);
        $user = $this->user();
        RateLimiter::hit('chat', (string) $user['id']);
        $text = trim($this->str('text', $cfg->chatMaxChars));
        $format = strtolower($this->str('document_format', 10));
        $skillCode = strtolower(trim($this->str('skill', 40)));
        $skill = $skillCode !== '' ? Skills::find($skillCode) : null;
        if ($skillCode !== '' && ! $skill) {
            throw new ApiException('Skill tidak tersedia.', 422);
        }
        if ($format === '' && $skill && $skill['default_format'] && ! array_key_exists('document_format', $this->input)) {
            $format = $skill['default_format'];
        }
        if ($format !== '' && ! isset(DocumentService::FORMATS[$format])) {
            throw new ApiException('Format dokumen tidak didukung.', 422);
        }
        $ids = $this->input['attachment_ids'] ?? [];
        if (! is_array($ids) || count($ids) > $cfg->attachmentMaxFiles) {
            throw new ApiException('Maksimal ' . $cfg->attachmentMaxFiles . ' lampiran per pesan.', 422);
        }
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids), static fn ($v) => (bool) preg_match('/^[a-f0-9]{32}$/', $v))));
        if ($text === '' && ! $ids) {
            throw new ApiException('Pesan tidak boleh kosong.', 422);
        }
        $attachments = $ids ? $this->db->table('attachments')->where('user_id', $user['id'])->where('message_id', null)->whereIn('public_id', $ids)->get()->getResultArray() : [];
        if (count($attachments) !== count($ids)) {
            throw new ApiException('Lampiran tidak ditemukan atau sudah dipakai.', 422);
        }
        if (array_sum(array_column($attachments, 'size')) > $cfg->attachmentMaxTotalBytes) {
            throw new ApiException('Total ukuran lampiran melebihi batas.', 422);
        }

        $conv = isset($this->input['uuid']) && $this->input['uuid'] !== '' ? $this->conversation($user) : null;
        $ws = $conv && $conv['workspace_id'] ? ['id' => (int) $conv['workspace_id']] : $this->workspace();
        $wsId = (int) $ws['id'];

        $model = $this->db->table('models m')->select('m.*, p.name AS provider_name, p.url, p.api_key_enc, p.id AS pid')
            ->join('providers p', 'p.id = m.provider_id')->where(['m.is_default' => 1, 'm.active' => 1, 'p.active' => 1])->get()->getRowArray();
        if (! $model) {
            throw new ApiException('Belum ada model aktif. Hubungi admin.', 503);
        }
        Entitlements::assert($wsId, 'chat', 0, 0, 'Chat');
        if ($skill && $skill['plan_feature']) {
            Entitlements::assert($wsId, $skill['plan_feature'], Skills::usedThisMonth($wsId, $skill['code']), 1, 'Skill ' . $skill['name']);
        }
        $capability = $skill['capability'] ?? 'chat';
        if ($capability === 'image') {
            if ($text === '') {
                throw new ApiException('Tulis deskripsi gambar yang ingin dibuat.', 422);
            }
            if (Settings::get('image.model') === '') {
                throw new ApiException('Skill Gambar belum dikonfigurasi admin (model gambar).', 503);
            }
            RateLimiter::hit('image', (string) $user['id']);
            $format = '';
        }
        if ($format !== '') {
            [, $start, $end] = Util::monthRange();
            $docsUsed = $this->db->table('generated_documents d')->join('workspace_members w', 'w.user_id = d.user_id AND w.workspace_id = ' . $wsId)
                ->where('d.created_at >=', $start)->where('d.created_at <', $end)->countAllResults();
            Entitlements::assert($wsId, 'generated_documents', $docsUsed, 1, 'Pembuatan dokumen');
        }

        $ctx = compact('user', 'text', 'format', 'skill', 'capability', 'ids', 'attachments', 'conv', 'wsId', 'model');
        $ctx['sources'] = [];
        if ($capability === 'image') {
            $ctx['usageId'] = null;

            return $ctx;
        }

        // Susun prompt.
        $system = 'Anda adalah asisten AI yang membantu dalam Bahasa Indonesia kecuali pengguna memakai bahasa lain. Jawab akurat, ringkas, dan gunakan Markdown bila membantu. Tanggal hari ini (UTC): ' . gmdate('Y-m-d') . '.';
        if ($skill) {
            $system .= "\n\n## Skill aktif: " . $skill['name'] . "\n" . $skill['system_prompt'];
        }
        if ($format !== '') {
            $system .= "\n\nPengguna meminta keluaran berupa dokumen " . strtoupper($format) . '. ' . DocumentService::instruction($format);
        }
        $messages = [['role' => 'system', 'content' => $system]];
        if ($conv) {
            $history = $this->db->table('messages')->select('role, content')->where('conversation_id', $conv['id'])
                ->orderBy('id', 'DESC')->limit($cfg->chatHistoryMessages)->get()->getResultArray();
            foreach (array_reverse($history) as $h) {
                $messages[] = ['role' => $h['role'], 'content' => mb_substr($h['content'], 0, 12000)];
            }
        }
        $userText = $text !== '' ? $text : 'Tolong analisis lampiran berikut.';
        $images = [];
        $budget = $cfg->attachmentTextLimit;
        foreach ($attachments as $att) {
            $extracted = (string) ($att['extracted_text'] ?? '');
            $vision = $att['kind'] === 'image' && (int) $model['vision_enabled'] === 1;
            if ($vision) {
                $bytes = @file_get_contents($cfg->attachmentPath . '/' . basename($att['stored_name']));
                if ($bytes !== false) {
                    $images[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $att['mime'] . ';base64,' . base64_encode($bytes)]];
                }
            }
            if ($extracted !== '' && $budget > 0) {
                $chunk = mb_substr($extracted, 0, $budget);
                $budget -= mb_strlen($chunk);
                $userText .= "\n\n--- Lampiran: " . $att['original_name'] . ($att['ocr_used'] ? ' (hasil OCR)' : '') . " ---\n" . $chunk;
            } elseif ($extracted === '' && ! $vision) {
                $userText .= "\n\n--- Lampiran: " . $att['original_name'] . " (teks tidak dapat diekstrak) ---";
            }
        }
        if ($capability === 'research') {
            RateLimiter::hit('research', (string) $user['id']);
            try {
                $ctx['sources'] = Research::search($text !== '' ? $text : ($attachments[0]['original_name'] ?? ''));
            } catch (\Throwable $e) {
                log_message('warning', '[research] {e}', ['e' => $e->getMessage()]);
                $ctx['research_error'] = $e->getMessage();
            }
            $userText = ($ctx['sources'] ? Research::context($ctx['sources']) . "\n\n---\nPertanyaan: " : "(Pencarian web tidak tersedia saat ini.)\n\nPertanyaan: ") . $userText;
        }
        $messages[] = ['role' => 'user', 'content' => $images ? array_merge([['type' => 'text', 'text' => $userText]], $images) : $userText];

        $chars = 0;
        foreach ($messages as $m) {
            $chars += is_string($m['content']) ? mb_strlen($m['content']) : mb_strlen($userText) + 1000 * count($images);
        }
        $ctx['messages'] = $messages;
        $ctx['maxTokens'] = $cfg->chatMaxOutputTokens;
        $ctx['usageId'] = Quota::reserve($user, $wsId, (int) $model['pid'], (int) $model['id'], $conv ? (int) $conv['id'] : null, (int) ceil($chars / 3.5) + $ctx['maxTokens']);

        return $ctx;
    }

    /** Jalankan permintaan ke provider & simpan hasil. $emit(type, payload) untuk streaming. */
    private function execute(array $ctx, ?callable $emit): array
    {
        ['user' => $user, 'text' => $text, 'format' => $format, 'skill' => $skill, 'capability' => $capability, 'ids' => $ids,
            'attachments' => $attachments, 'conv' => $conv, 'wsId' => $wsId, 'model' => $model, 'usageId' => $usageId] = $ctx;
        $isNew = $conv === null;
        $userMessageId = null;
        $provider = ['id' => $model['pid'], 'name' => $model['provider_name'], 'url' => $model['url'], 'api_key_enc' => $model['api_key_enc']];
        try {
            if ($isNew) {
                $title = Util::title($text !== '' ? $text : ($attachments[0]['original_name'] ?? 'Percakapan dengan lampiran'), 60) ?: 'Percakapan baru';
                $this->db->table('conversations')->insert([
                    'uuid' => Util::uuid4(), 'user_id' => $user['id'], 'workspace_id' => $wsId, 'title' => $title,
                    'created_at' => Util::now(), 'updated_at' => Util::now(),
                ]);
                $conv = $this->db->table('conversations')->where('id', $this->db->insertID())->get()->getRowArray();
            }
            $this->db->table('messages')->insert(['conversation_id' => $conv['id'], 'role' => 'user', 'content' => $text, 'skill_code' => $skill['code'] ?? null, 'created_at' => Util::now()]);
            $userMessageId = (int) $this->db->insertID();
            if ($ids) {
                $this->db->table('attachments')->where('user_id', $user['id'])->where('message_id', null)->whereIn('public_id', $ids)->update(['message_id' => $userMessageId]);
            }
            if ($emit) {
                $emit('meta', ['id' => (int) $conv['id'], 'uuid' => $conv['uuid'], 'title' => $conv['title'], 'skill' => $skill['code'] ?? null]);
            }

            if ($capability === 'image') {
                if ($emit) {
                    $emit('status', 'Membuat gambar…');
                }
                $imgProvider = $provider;
                if ((int) Settings::get('image.provider_id') > 0) {
                    $imgProvider = $this->db->table('providers')->where(['id' => (int) Settings::get('image.provider_id'), 'active' => 1])->get()->getRowArray() ?: $provider;
                }
                $prompt = $text . ($skill['system_prompt'] ? "\n\n" . $skill['system_prompt'] : '');
                $img = ProviderClient::image($imgProvider, (string) Settings::get('image.model'), mb_substr($prompt, 0, 3800), (string) Settings::get('image.size'));
                $result = ['content' => "Gambar dibuat.\n\n" . ($img['revised_prompt'] ? '_Prompt: ' . $img['revised_prompt'] . '_' : '_Prompt: ' . $text . '_'), 'usage' => null, 'image' => $img];
            } elseif ($emit) {
                if ($ctx['sources']) {
                    $emit('sources', ['sources' => $ctx['sources']]);
                }
                $result = ProviderClient::chatStream($provider, $model['upstream'], $ctx['messages'], $ctx['maxTokens'], static fn (string $d) => $emit('delta', $d));
            } else {
                $result = ProviderClient::chat($provider, $model['upstream'], $ctx['messages'], $ctx['maxTokens']);
            }
        } catch (\Throwable $e) {
            if ($usageId) {
                Quota::cancel($usageId);
            }
            if ($userMessageId) {
                if ($ids) {
                    $this->db->table('attachments')->where('message_id', $userMessageId)->update(['message_id' => null]);
                }
                $this->db->table('messages')->where('id', $userMessageId)->delete();
            }
            if ($isNew && $conv) {
                $this->db->table('conversations')->where('id', $conv['id'])->delete();
            }
            if ($e instanceof ApiException && $e->status() === 502) {
                $this->db->table('providers')->where('id', $model['pid'])->update(['last_status' => 'error', 'last_error' => mb_substr($e->getMessage(), 0, 255), 'last_checked_at' => Util::now()]);
            }
            throw $e;
        }

        $answer = $result['content'];
        $content = $answer;
        $docFile = null;
        if (! empty($result['image'])) {
            $dir = config(ChatAI::class)->documentPath;
            if (! is_dir($dir)) {
                mkdir($dir, 0750, true);
            }
            $ext = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$result['image']['mime']];
            $stored = Util::token(20) . '.' . $ext;
            file_put_contents($dir . '/' . $stored, $result['image']['bytes']);
            $docFile = ['name' => 'gambar.' . $ext, 'stored_name' => $stored, 'mime' => $result['image']['mime'], 'size' => strlen($result['image']['bytes']), 'kind' => 'image'];
        } elseif ($format !== '') {
            try {
                if ($emit) {
                    $emit('status', 'Menyusun dokumen ' . strtoupper($format) . '…');
                }
                $docFile = DocumentService::generate($format, $answer, $conv['title']) + ['kind' => 'document'];
                $content = 'Dokumen ' . strtoupper($format) . " siap diunduh.\n\n" . $answer;
            } catch (\Throwable $e) {
                log_message('error', '[document] gagal membuat {f}: {err}', ['f' => $format, 'err' => $e->getMessage()]);
                $content = '_Dokumen ' . strtoupper($format) . " gagal dibuat; berikut isinya sebagai teks._\n\n" . $answer;
            }
        }
        $meta = $ctx['sources'] ? ['sources' => $ctx['sources']] : (isset($ctx['research_error']) ? ['research_error' => $ctx['research_error']] : null);
        $this->db->table('messages')->insert(['conversation_id' => $conv['id'], 'role' => 'assistant', 'content' => $content, 'model_id' => $model['id'],
            'skill_code' => $skill['code'] ?? null, 'meta_json' => $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null, 'created_at' => Util::now()]);
        $assistantId = (int) $this->db->insertID();
        $document = null;
        if ($docFile) {
            $this->db->table('generated_documents')->insert([
                'message_id' => $assistantId, 'user_id' => $user['id'], 'name' => $docFile['name'], 'kind' => $docFile['kind'], 'stored_name' => $docFile['stored_name'],
                'mime' => $docFile['mime'], 'size' => $docFile['size'], 'created_at' => Util::now(),
            ]);
            $document = ['message_id' => $assistantId, 'name' => $docFile['name'], 'kind' => $docFile['kind'], 'size' => $docFile['size']];
        }
        $this->db->table('conversations')->where('id', $conv['id'])->update(['updated_at' => Util::now()]);
        $this->db->table('providers')->where('id', $model['pid'])->update(['last_status' => 'ok', 'last_error' => null, 'last_checked_at' => Util::now()]);
        if ($usageId) {
            Quota::complete($usageId, $result['usage'], (int) $conv['id']);
        }
        $fresh = $this->db->table('users')->where('id', $user['id'])->get()->getRowArray();

        return ['id' => (int) $conv['id'], 'uuid' => $conv['uuid'], 'message_id' => $assistantId, 'answer' => $content, 'document' => $document,
            'skill' => $skill['code'] ?? null, 'sources' => $ctx['sources'], 'quota' => Quota::status($fresh)];
    }
}
