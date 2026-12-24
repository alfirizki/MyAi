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
use App\Libraries\Moderation;
use App\Libraries\SafeHttp;
use App\Libraries\Settings;
use App\Libraries\StreamStopped;
use App\Libraries\Skills;
use App\Libraries\RateLimiter;
use App\Libraries\UserStorage;
use App\Libraries\Util;
use App\Libraries\Workspaces;
use CodeIgniter\HTTP\ResponseInterface;
use Config\ChatAI;

/** Percakapan, chat ke provider, lampiran, dokumen, berbagi. */
class ChatApi extends BaseApi
{
    private const PAGE = 50;

    /** Hapus file fisik lampiran & dokumen milik user (dipakai saat hapus akun). */
    public static function deleteUserFiles(int $userId): void
    {
        $db = db_connect();
        foreach ($db->table('attachments')->select('stored_name')->where('user_id', $userId)->get()->getResultArray() as $r) {
            UserStorage::delete($userId, 'attachments', $r['stored_name']);
        }
        foreach ($db->table('generated_documents')->select('stored_name')->where('user_id', $userId)->get()->getResultArray() as $r) {
            UserStorage::delete($userId, 'documents', $r['stored_name']);
        }
        UserStorage::deleteUser($userId);
    }

    public static function deleteConversationFiles(int $conversationId): void
    {
        $db = db_connect();
        $att = $db->table('attachments a')->select('a.user_id, a.stored_name')->join('messages m', 'm.id = a.message_id')->where('m.conversation_id', $conversationId)->get()->getResultArray();
        foreach ($att as $r) {
            UserStorage::delete((int) $r['user_id'], 'attachments', $r['stored_name']);
        }
        $docs = $db->table('generated_documents d')->select('d.user_id, d.stored_name')->join('messages m', 'm.id = d.message_id')->where('m.conversation_id', $conversationId)->get()->getResultArray();
        foreach ($docs as $r) {
            UserStorage::delete((int) $r['user_id'], 'documents', $r['stored_name']);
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
        $builder = $this->db->table('conversations')->select('conversations.id, conversations.uuid, conversations.title, conversations.pinned, conversations.archived, conversations.updated_at, p.uuid AS project_uuid, p.name AS project_name, p.color AS project_color')
            ->join('projects p', 'p.id = conversations.project_id', 'left')
            ->where('conversations.user_id', $user['id'])->where('conversations.workspace_id', $ws['id']);
        $projectUuid = $this->str('project', 36);
        if ($projectUuid !== '') {
            $builder->where('p.uuid', $projectUuid)->where('p.user_id', $user['id']);
        }
        $q = trim($this->str('q', 100));
        if ($q !== '') {
            // Judul ATAU isi pesan (LIKE dengan escape wildcard).
            $like = '%' . $this->db->escapeLikeString($q) . '%';
            $builder->groupStart()->like('conversations.title', $q)
                ->orWhere('EXISTS (SELECT 1 FROM messages mm WHERE mm.conversation_id = conversations.id AND mm.content LIKE ' . $this->db->escape($like) . " ESCAPE '!')", null, false)
                ->groupEnd();
        }
        $rows = $builder->orderBy('conversations.pinned', 'DESC')->orderBy('conversations.updated_at', 'DESC')->orderBy('conversations.id', 'DESC')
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
        $messages = $this->db->table('messages m')->select('m.id, m.role, m.content, m.skill_code, m.meta_json, m.feedback, m.created_at, md.name AS model')
            ->join('models md', 'md.id = m.model_id', 'left')->where('m.conversation_id', $conv['id'])->orderBy('m.id')->get()->getResultArray();
        $attachments = $this->db->table('attachments a')->select('a.message_id, a.original_name AS name, a.size, a.kind')
            ->join('messages m', 'm.id = a.message_id')->where('m.conversation_id', $conv['id'])->orderBy('a.id')->get()->getResultArray();
        $documents = $this->db->table('generated_documents d')->select('d.message_id, d.name, d.kind, d.size')
            ->join('messages m', 'm.id = d.message_id')->where('m.conversation_id', $conv['id'])->get()->getResultArray();
        $project = $conv['project_id'] ? $this->db->table('projects')->select('uuid, name, color')->where(['id' => $conv['project_id'], 'user_id' => $user['id']])->get()->getRowArray() : null;
        $share = $this->db->table('conversation_shares')->select('expires_at')->where(['conversation_id' => $conv['id'], 'revoked_at' => null])
            ->where('expires_at >', Util::now())->orderBy('id', 'DESC')->get()->getRowArray();
        foreach ($messages as &$m) {
            $m['id'] = (int) $m['id'];
            $meta = $m['meta_json'] ? json_decode($m['meta_json'], true) : null;
            $m['sources'] = $meta['sources'] ?? [];
            $m['queries'] = $meta['queries'] ?? [];
            $m['stopped'] = ! empty($meta['stopped']);
            $m['research_error'] = self::researchNote($meta['research_error'] ?? null, $user);
            $m['feedback'] = $m['feedback'] === null ? 0 : (int) $m['feedback'];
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
            'conversation' => ['id' => (int) $conv['id'], 'uuid' => $conv['uuid'], 'title' => $conv['title'], 'pinned' => (int) $conv['pinned'], 'archived' => (int) $conv['archived'], 'shared_until' => $share['expires_at'] ?? null,
                'project' => $project ? ['uuid' => $project['uuid'], 'name' => $project['name'], 'color' => $project['color']] : null],
            'messages' => $messages, 'attachments' => $attachments, 'documents' => $documents,
        ];
    }

    public function delete(): array
    {
        $user = $this->user();
        $conv = $this->conversation($user);
        \App\Libraries\ContentAudit::archive((int) $conv['id'], 'delete');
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

    /** Status OCR latar belakang lampiran milik pengguna (?ids=a,b). */
    public function attachmentStatus(): array
    {
        $user = $this->user();
        $ids = array_slice(array_filter(explode(',', (string) $this->request->getGet('ids')), static fn ($v) => (bool) preg_match('/^[a-f0-9]{32}$/', $v)), 0, 20);
        if (! $ids) {
            return ['attachments' => []];
        }
        $own = array_column($this->db->table('attachments')->select('public_id')->where('user_id', $user['id'])->whereIn('public_id', $ids)->get()->getResultArray(), 'public_id');

        return ['attachments' => array_values(array_filter(array_map([AttachmentService::class, 'summary'], $own)))];
    }

    public function documentDownload(): ResponseInterface
    {
        $user = $this->user();
        $doc = $this->db->table('generated_documents d')->select('d.*')
            ->join('messages m', 'm.id = d.message_id')->join('conversations c', 'c.id = m.conversation_id')
            ->where('d.message_id', (int) $this->int('message_id'))->where('c.user_id', $user['id'])->get()->getRowArray();
        $path = $doc ? UserStorage::path((int) $doc['user_id'], 'documents', $doc['stored_name']) : null;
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
        $user = $this->user();

        return Quota::status($user, (int) $this->workspace()['id']);
    }

    /** Daftar skill aktif untuk composer. */
    public function skills(): array
    {
        $user = $this->user();
        $rows = $this->db->table('skills')->where('active', 1)->orderBy('sort_order')->get()->getResultArray();
        $ws = Workspaces::current($user);

        return ['skills' => array_map([Skills::class, 'publicView'], $rows), 'research_live' => Research::configured(), 'image_ready' => Settings::get('image.model') !== '',
            'models' => self::selectableModels(), 'model_choice' => Entitlements::feature((int) $ws['id'], 'model_choice')['enabled']];
    }

    /** Model yang boleh dipilih pengguna (aktif, provider aktif, ditandai dapat dipilih). */
    public static function selectableModels(): array
    {
        $rows = db_connect()->table('models m')->select('m.id, m.name, m.vision_enabled, m.is_default')->join('providers p', 'p.id = m.provider_id')
            ->where(['m.active' => 1, 'p.active' => 1, 'm.kind' => 'chat'])->groupStart()->where('m.user_selectable', 1)->orWhere('m.is_default', 1)->groupEnd()
            ->orderBy('m.is_default', 'DESC')->orderBy('m.name')->get()->getResultArray();

        return array_map(static fn ($m) => ['id' => (int) $m['id'], 'name' => $m['name'], 'vision' => (bool) $m['vision_enabled'], 'is_default' => (bool) $m['is_default']], $rows);
    }

    /** Umpan balik jawaban: 1 (membantu), -1 (tidak membantu), 0 (hapus). */
    public function feedback(): array
    {
        $user = $this->user();
        $value = (int) $this->int('value', 0);
        if (! in_array($value, [-1, 0, 1], true)) {
            throw new ApiException('Nilai umpan balik tidak valid.', 422);
        }
        $msg = $this->db->table('messages m')->select('m.id')->join('conversations c', 'c.id = m.conversation_id')
            ->where(['m.id' => (int) $this->int('message_id', 0), 'm.role' => 'assistant', 'c.user_id' => $user['id']])->get()->getRowArray();
        if (! $msg) {
            throw new ApiException('Pesan tidak ditemukan.', 404);
        }
        $this->db->table('messages')->where('id', $msg['id'])->update(['feedback' => $value ?: null]);

        return ['ok' => true, 'feedback' => $value];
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
        $this->user(); // 401 tetap dikembalikan sebagai JSON biasa
        session_write_close(); // jangan kunci sesi selama stream berlangsung
        ignore_user_abort(true); // tombol Stop: tetap simpan jawaban parsial lalu berhenti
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
        // Stream dimulai sebelum pencarian web / menunggu model, dengan komentar SSE berkala:
        // koneksi yang diam terlalu lama diputus proxy (Cloudflare, Nginx) atau browser → "NetworkError".
        SafeHttp::$heartbeat = static function (): void {
            if (! connection_aborted()) {
                echo ": ping\n\n";
                @flush();
            }
        };
        $emit = static function (string $type, $payload) use ($send): void {
            if (connection_aborted()) {
                return;
            }
            $type === 'delta' ? $send('delta', ['t' => $payload]) : $send($type, is_array($payload) ? $payload : ['text' => (string) $payload]);
        };
        try {
            $ctx = $this->prepare($emit);
            $send('done', $this->execute($ctx, $emit));
        } catch (ApiException $e) {
            $send('error', ['error' => $e->getMessage(), 'status' => $e->status()] + $e->extra());
        } catch (\Throwable $e) {
            log_message('error', '[chat_stream] {cid}: {msg}', ['cid' => Util::correlationId(), 'msg' => $e->getMessage()]);
            $send('error', ['error' => 'Terjadi kesalahan pada server. Kode referensi: ' . Util::correlationId(), 'status' => 500]);
        } finally {
            SafeHttp::$heartbeat = null;
        }

        return service('response')->setStatusCode(200)->setBody('');
    }

    /** Validasi, entitlement, skill, susun prompt, reservasi kuota. */
    private function prepare(?callable $emit = null): array
    {
        $cfg = config(ChatAI::class);
        $user = $this->user();
        RateLimiter::hit('chat', (string) $user['id']);
        $text = trim($this->str('text', $cfg->chatMaxChars));
        $editId = (int) $this->int('edit_message_id', 0);
        $reuseMode = $editId > 0 || (bool) $this->bool('regenerate');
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
        $ids = $reuseMode ? [] : ($this->input['attachment_ids'] ?? []);
        if (! is_array($ids) || count($ids) > $cfg->attachmentMaxFiles) {
            throw new ApiException('Maksimal ' . $cfg->attachmentMaxFiles . ' lampiran per pesan.', 422);
        }
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids), static fn ($v) => (bool) preg_match('/^[a-f0-9]{32}$/', $v))));
        if ($text === '' && ! $ids && ! ($reuseMode && ! $editId)) {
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
        $project = null;
        if ($conv && $conv['project_id']) {
            $project = $this->db->table('projects')->where(['id' => $conv['project_id'], 'user_id' => $user['id']])->get()->getRowArray();
        } elseif (! $conv && ($pu = $this->str('project', 36)) !== '') {
            $project = $this->db->table('projects')->where(['uuid' => $pu, 'user_id' => $user['id']])->get()->getRowArray();
            if (! $project) {
                throw new ApiException('Proyek tidak ditemukan.', 404);
            }
        }

        // Buat ulang / edit: pakai pesan pengguna yang sudah ada; jawaban sesudahnya diganti setelah berhasil.
        $reuse = null;
        if ($reuseMode) {
            if (! $conv) {
                throw new ApiException('Percakapan tidak ditemukan.', 404);
            }
            $q = $this->db->table('messages')->where(['conversation_id' => $conv['id'], 'role' => 'user']);
            $reuse = ($editId ? $q->where('id', $editId) : $q->orderBy('id', 'DESC')->limit(1))->get()->getRowArray();
            if (! $reuse) {
                throw new ApiException('Pesan tidak ditemukan.', 404);
            }
            if (! $editId) {
                $text = (string) $reuse['content'];
            }
            $attachments = $this->db->table('attachments')->where('message_id', $reuse['id'])->orderBy('id')->get()->getResultArray();
            if ($text === '' && ! $attachments) {
                throw new ApiException('Pesan tidak boleh kosong.', 422);
            }
            if (! array_key_exists('skill', $this->input) && $reuse['skill_code'] && ! $editId) {
                $skill = Skills::find($reuse['skill_code']);
            }
            if (! array_key_exists('document_format', $this->input) && ! $editId) {
                $reply = $this->db->table('messages')->select('id, role')->where('conversation_id', $conv['id'])->where('id >', $reuse['id'])->orderBy('id')->limit(1)->get()->getRowArray();
                $prev = $reply && $reply['role'] === 'assistant'
                    ? $this->db->table('generated_documents')->select('name')->where(['message_id' => $reply['id'], 'kind' => 'document'])->get()->getRowArray() : null;
                $ext = $prev ? strtolower(pathinfo($prev['name'], PATHINFO_EXTENSION)) : '';
                $format = isset(DocumentService::FORMATS[$ext]) ? $ext : '';
            }
        }

        // Skill & format otomatis dari isi pesan (formulir tidak lagi menampilkan pilihan skill/format).
        $autoSkill = false;
        $researchBlocked = null;
        $web = false;
        if (! $skill && ! array_key_exists('skill', $this->input) && ! ($reuse && ! $editId)) {
            $routed = \App\Libraries\SkillRouter::route($text, (bool) $attachments, $wsId);
            $skill = $routed['skill'];
            $autoSkill = $skill !== null;
            $researchBlocked = $routed['research_blocked'] ?? null;
            $web = (bool) ($routed['web'] ?? false);
            if (! array_key_exists('document_format', $this->input) || $this->input['document_format'] === '') {
                $format = $routed['format'];
            }
        }

        $models = static fn () => db_connect()->table('models m')->select('m.*, p.name AS provider_name, p.url, p.api_key_enc, p.id AS pid')
            ->join('providers p', 'p.id = m.provider_id')->where(['m.active' => 1, 'p.active' => 1, 'm.kind' => 'chat']);
        $modelId = (int) $this->int('model_id', 0);
        $model = null;
        if ($modelId > 0 && ! Entitlements::feature($wsId, 'model_choice')['enabled']) {
            throw new ApiException('Pilih model tidak tersedia di paket workspace Anda — model dipilih otomatis. Tingkatkan paket untuk memilih model.', 403, ['feature' => 'model_choice']);
        }
        if ($modelId > 0) {
            $model = $models()->where('m.id', $modelId)->groupStart()->where('m.user_selectable', 1)->orWhere('m.is_default', 1)->groupEnd()->get()->getRowArray();
            if (! $model) {
                throw new ApiException('Model yang dipilih tidak tersedia. Pilih model lain.', 422);
            }
        }
        $model ??= $models()->where('m.is_default', 1)->get()->getRowArray();
        if (! $model) {
            throw new ApiException('Belum ada model aktif. Hubungi admin.', 503);
        }
        $fallbacks = $models()->where('m.fallback_order IS NOT NULL', null, false)->where('m.id !=', $model['id'])->orderBy('m.fallback_order')->limit(3)->get()->getResultArray();
        Entitlements::assert($wsId, 'chat', 0, 0, 'Chat');
        Moderation::assert($text, 'chat', $user, $wsId);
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
        // Lampiran Excel + permintaan rekap/resume/tambah sheet → sheet baru ditulis langsung ke file pengguna.
        $sheetAtt = null;
        if ($capability !== 'image' && $attachments && \App\Libraries\SheetEditor::wants($text)) {
            foreach ($attachments as $att) {
                if (\App\Libraries\SheetEditor::isWorkbook($att)) {
                    $sheetAtt = $att;
                    $format = ''; // hasilnya file Excel asli + sheet baru, bukan dokumen dari teks jawaban
                    break;
                }
            }
        }
        if ($format !== '' || $sheetAtt) {
            [, $start, $end] = \App\Libraries\Period::workspace($wsId);
            $docsUsed = $this->db->table('generated_documents d')->join('workspace_members w', 'w.user_id = d.user_id AND w.workspace_id = ' . $wsId)
                ->where('d.created_at >=', $start)->where('d.created_at <', $end)->countAllResults();
            Entitlements::assert($wsId, 'generated_documents', $docsUsed, 1, 'Pembuatan dokumen');
        }
        if ($format !== '' || $capability === 'image' || $sheetAtt) {
            \App\Libraries\StorageQuota::assert((int) $user['id'], $wsId, 64 * 1024, $capability === 'image' ? 'Gambar' : 'Dokumen');
        }

        $ctx = compact('user', 'text', 'format', 'skill', 'capability', 'ids', 'attachments', 'conv', 'wsId', 'model', 'fallbacks', 'reuse', 'project');
        $ctx['editText'] = $editId ? $text : null;
        $ctx['autoSkill'] = $autoSkill;
        $ctx['sheet_att'] = $sheetAtt;
        $ctx['web'] = $web;   // skill lain + pertanyaan butuh info terkini → tambahkan hasil web
        $ctx['sources'] = [];
        if ($researchBlocked !== null) {
            $ctx['research_error'] = $researchBlocked;
        }
        if ($capability === 'image') {
            $ctx['usageId'] = null;

            return $ctx;
        }

        // Susun prompt.
        $system = 'Anda adalah asisten AI yang membantu dalam Bahasa Indonesia kecuali pengguna memakai bahasa lain. Jawab akurat, ringkas, dan gunakan Markdown bila membantu. Tanggal & jam sekarang: ' . \App\Libraries\Period::wib(\App\Libraries\Util::now()) . ' (zona waktu WIB/GMT+7).';
        if (Settings::get('ai.memory_enabled')) {
            if (! $reuse && ($fact = \App\Libraries\Memory::extractRemember($text)) !== null && (int) ($user['memory_enabled'] ?? 1) === 1) {
                \App\Libraries\Memory::add((int) $user['id'], $fact, 'chat');
                $ctx['memory_saved'] = $fact;
            }
            if (($personal = \App\Libraries\Memory::prompt($user)) !== null) {
                $system .= "\n\n" . $personal;
            }
        }
        if ($project) {
            $system .= "\n\n## Proyek: " . $project['name'] . ($project['description'] ? ' — ' . $project['description'] : '');
            if (trim((string) $project['instructions']) !== '') {
                $system .= "\nInstruksi proyek dari pengguna:\n" . trim($project['instructions']);
            }
            if ($emit) {
                $emit('status', 'Mencari di basis pengetahuan proyek…');
            }
            if (($kb = \App\Libraries\Knowledge::context((int) $project['id'], $text)) !== null) {
                $system .= "\n\n" . $kb;
            }
        }
        if ($skill) {
            $system .= "\n\n## Skill aktif: " . $skill['name'] . "\n" . $skill['system_prompt'];
        }
        if ($format !== '') {
            $system .= "\n\nPengguna meminta keluaran berupa dokumen " . strtoupper($format) . '. '
                . (\App\Libraries\DocSpec::enabled($format) ? \App\Libraries\DocSpec::instruction($format) : DocumentService::instruction($format));
        }
        $messages = [['role' => 'system', 'content' => $system]];
        if ($conv) {
            $hq = $this->db->table('messages')->select('role, content')->where('conversation_id', $conv['id']);
            if ($reuse) {
                $hq->where('id <', $reuse['id']);
            }
            $history = $hq->orderBy('id', 'DESC')->limit($cfg->chatHistoryMessages)->get()->getResultArray();
            foreach (array_reverse($history) as $h) {
                $messages[] = ['role' => $h['role'], 'content' => mb_substr($h['content'], 0, 12000)];
            }
        }
        $userText = $text !== '' ? $text : 'Tolong analisis lampiran berikut.';
        $images = [];
        $budget = $cfg->attachmentTextLimit;
        $attachments = AttachmentService::awaitExtraction($attachments, $emit); // OCR latar belakang yang belum selesai
        foreach ($attachments as $att) {
            $extracted = (string) ($att['extracted_text'] ?? '');
            $vision = $att['kind'] === 'image' && (int) $model['vision_enabled'] === 1;
            if ($vision) {
                $bytes = @file_get_contents(UserStorage::path((int) $att['user_id'], 'attachments', $att['stored_name']));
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
        if ($capability === 'research' || ! empty($ctx['web'])) {
            RateLimiter::hit('research', (string) $user['id']);
            if ($emit) {
                $emit('status', 'Mencari sumber web…');
            }
            try {
                $question = $text !== '' ? $text : ($attachments[0]['original_name'] ?? '');
                // 1) AI menyusun kueri dari percakapan, 2) cari semua kueri & urutkan, 3) baca isi halaman teratas.
                if ($emit && Settings::get('research.smart_query')) {
                    $emit('status', 'Menyusun kata kunci pencarian…');
                }
                Research::$trail = [];
                Research::$searxDead = [];
                $history = array_values(array_filter($messages, static fn ($m) => $m['role'] !== 'system'));
                $planner = static fn (array $msgs): string => ProviderClient::chat(self::providerOf($model), $model['upstream'], $msgs, 160, 15)['content'];
                if (Settings::get('research.deep_enabled') && Research::isDeep($question)) {
                    // Riset mendalam: rencana → beberapa putaran cari/baca → refleksi celah → laporan bersitasi.
                    $deepAsk = static fn (array $msgs): string => ProviderClient::chat(self::providerOf($model), $model['upstream'], $msgs, 700, 25)['content'];
                    $deep = Research::deep($question, $history, $deepAsk, $emit ? static fn (string $m) => $emit('status', $m) : null);
                    $ctx['research_queries'] = $deep['queries'];
                    $ctx['sources'] = $deep['sources'];
                    $ctx['extracts'] = $deep['extracts'];
                    $ctx['deep_brief'] = Research::deepBrief($deep['plan'], $deep['gaps']);
                    $queries = [];
                } else {
                    $queries = Research::plan($question, $history, $planner);
                    $ctx['research_queries'] = $queries;
                    if ($emit) {
                        $emit('status', 'Mencari: ' . implode(' · ', $queries));
                    }
                    $ctx['sources'] = Research::searchMany($question, $queries);
                }
                if ($queries && $ctx['sources'] && (int) Settings::get('research.read_pages') > 0) {
                    if ($emit) {
                        $emit('status', 'Membaca isi halaman sumber…');
                    }
                    $ctx['extracts'] = Research::readPages($ctx['sources'], $question . ' ' . implode(' ', $queries));
                }
            } catch (\Throwable $e) {
                log_message('warning', '[research] {e}', ['e' => $e->getMessage()]);
                $ctx['research_error'] = $e->getMessage();
            }
            if (! $ctx['sources'] && ! isset($ctx['research_error'])) {
                $ctx['research_error'] = Research::configured() ? 'Tidak ada hasil pencarian web untuk pertanyaan ini.' : 'Mesin pencari belum diatur admin.';
                // Admin melihat langkah pencarian agar penyebab hasil kosong mudah ditelusuri.
                if (($user['role'] ?? '') === 'admin' && Research::configured()) {
                    $ctx['research_error'] .= ' Diagnosis (hanya admin) — kata kunci: ' . implode(' · ', $ctx['research_queries'] ?? []) . '. Langkah: ' . implode('; ', array_slice(Research::$trail, 0, 12)) . '.';
                }
            }
            $userText = ($ctx['sources'] ? Research::context($ctx['sources'], $ctx['extracts'] ?? []) . (isset($ctx['deep_brief']) ? "\n\n" . $ctx['deep_brief'] : '') . "\n\n---\nPertanyaan: " : "(Pencarian web tidak tersedia saat ini.)\n\nPertanyaan: ") . $userText;
        }
        $messages[] = ['role' => 'user', 'content' => $images ? array_merge([['type' => 'text', 'text' => $userText]], $images) : $userText];

        $chars = 0;
        foreach ($messages as $m) {
            $chars += is_string($m['content']) ? mb_strlen($m['content']) : mb_strlen($userText) + 1000 * count($images);
        }
        $ctx['messages'] = $messages;
        $ctx['maxTokens'] = $cfg->chatMaxOutputTokens;
        if (\App\Libraries\DocSpec::enabled($format)) {
            // Spesifikasi JSON lebih panjang dari Markdown.
            $ctx['maxTokens'] = max($ctx['maxTokens'], min(64000, max(2000, (int) Settings::get('office.max_tokens'))));
        }
        $ctx['usageId'] = Quota::reserve($user, $wsId, (int) $model['pid'], (int) $model['id'], $conv ? (int) $conv['id'] : null, (int) ceil($chars / 3.5) + $ctx['maxTokens']);

        return $ctx;
    }

    /** Jalankan permintaan ke provider & simpan hasil. $emit(type, payload) untuk streaming. */
    private function execute(array $ctx, ?callable $emit): array
    {
        ['user' => $user, 'text' => $text, 'format' => $format, 'skill' => $skill, 'capability' => $capability, 'ids' => $ids,
            'attachments' => $attachments, 'conv' => $conv, 'wsId' => $wsId, 'model' => $model, 'usageId' => $usageId] = $ctx;
        $reuse = $ctx['reuse'] ?? null;
        $isNew = $conv === null;
        $userMessageId = $reuse ? (int) $reuse['id'] : null;
        $stopped = false;
        $partial = '';
        try {
            if ($isNew) {
                $title = Util::title($text !== '' ? $text : ($attachments[0]['original_name'] ?? 'Percakapan dengan lampiran'), 60) ?: 'Percakapan baru';
                $this->db->table('conversations')->insert([
                    'uuid' => Util::uuid4(), 'user_id' => $user['id'], 'workspace_id' => $wsId, 'title' => $title, 'project_id' => $ctx['project']['id'] ?? null,
                    'created_at' => Util::now(), 'updated_at' => Util::now(),
                ]);
                $conv = $this->db->table('conversations')->where('id', $this->db->insertID())->get()->getRowArray();
            }
            if (! $reuse) {
                $this->db->table('messages')->insert(['conversation_id' => $conv['id'], 'role' => 'user', 'content' => $text, 'skill_code' => $skill['code'] ?? null, 'created_at' => Util::now()]);
                $userMessageId = (int) $this->db->insertID();
                \App\Libraries\ContentAudit::inspect($user, (int) $wsId, 'chat', $text, ['conversation_id' => (int) $conv['id'], 'message_id' => $userMessageId]);
                if ($ids) {
                    $this->db->table('attachments')->where('user_id', $user['id'])->where('message_id', null)->whereIn('public_id', $ids)->update(['message_id' => $userMessageId]);
                }
            }
            if ($emit) {
                $emit('meta', ['id' => (int) $conv['id'], 'uuid' => $conv['uuid'], 'title' => $conv['title'], 'skill' => $skill['code'] ?? null,
                    'memory_saved' => $ctx['memory_saved'] ?? null, 'project' => isset($ctx['project']) ? ['uuid' => $ctx['project']['uuid'], 'name' => $ctx['project']['name'], 'color' => $ctx['project']['color']] : null,
                    'user_message_id' => $userMessageId, 'replaces_after' => $reuse ? (int) $reuse['id'] : null, 'model' => $model['name'],
                    'skill_name' => $skill['name'] ?? null, 'capability' => $capability, 'format' => $format ?: null, 'auto' => (bool) ($ctx['autoSkill'] ?? false)]);
            }

            if ($capability === 'image') {
                if ($emit) {
                    $emit('status', 'Membuat gambar…');
                }
                $imgProvider = self::providerOf($model);
                if ((int) Settings::get('image.provider_id') > 0) {
                    $imgProvider = $this->db->table('providers')->where(['id' => (int) Settings::get('image.provider_id'), 'active' => 1])->get()->getRowArray() ?: $imgProvider;
                }
                $prompt = $text . ($skill['system_prompt'] ? "\n\n" . $skill['system_prompt'] : '');
                $img = ProviderClient::image($imgProvider, (string) Settings::get('image.model'), mb_substr($prompt, 0, 3800), (string) Settings::get('image.size'));
                $result = ['content' => "Gambar dibuat.\n\n" . ($img['revised_prompt'] ? '_Prompt: ' . $img['revised_prompt'] . '_' : '_Prompt: ' . $text . '_'), 'usage' => null, 'image' => $img];
            } elseif (! empty($ctx['sheet_att']) && ($result = $this->sheetEdit($ctx, $emit, $model)) !== null) {
                // sheet rekap sudah ditulis ke file Excel pengguna
            } else {
                if ($emit && $ctx['sources']) {
                    $emit('sources', ['sources' => $ctx['sources'], 'queries' => $ctx['research_queries'] ?? []]);
                }
                // Model utama lalu cadangan (failover hanya bila belum ada teks yang terkirim).
                $hasImages = false;
                foreach ($ctx['messages'] as $m) {
                    $hasImages = $hasImages || is_array($m['content']);
                }
                $candidates = [$model];
                foreach ($ctx['fallbacks'] ?? [] as $fb) {
                    if (! $hasImages || ! empty($fb['vision_enabled'])) {
                        $candidates[] = $fb;
                    }
                }
                $result = null;
                foreach ($candidates as $i => $candidate) {
                    $sent = false;
                    try {
                        if ($emit) {
                            $result = ProviderClient::chatStream(self::providerOf($candidate), $candidate['upstream'], $ctx['messages'], $ctx['maxTokens'],
                                static function (string $d) use ($emit, &$partial, &$sent): void {
                                    $sent = true;
                                    $partial .= $d;
                                    $emit('delta', $d);
                                    if (connection_aborted()) {
                                        throw new StreamStopped('Dihentikan oleh pengguna.');
                                    }
                                });
                        } else {
                            $result = ProviderClient::chat(self::providerOf($candidate), $candidate['upstream'], $ctx['messages'], $ctx['maxTokens']);
                        }
                        $model = $candidate;
                        break;
                    } catch (StreamStopped $e) {
                        $model = $candidate;
                        $stopped = true;
                        $result = ['content' => $partial, 'usage' => null];
                        break;
                    } catch (\Throwable $e) {
                        $retryable = ! $sent && (! $e instanceof ApiException || $e->status() >= 500);
                        if ($e instanceof ApiException && $e->status() === 502 || ! $e instanceof ApiException) {
                            $this->markProvider((int) $candidate['pid'], mb_substr($e->getMessage(), 0, 255));
                        }
                        if (! $retryable || ! isset($candidates[$i + 1])) {
                            throw $e;
                        }
                        log_message('warning', '[chat] model {m} gagal, beralih ke cadangan: {err}', ['m' => $candidate['name'], 'err' => $e->getMessage()]);
                        if ($emit) {
                            $emit('status', 'Beralih ke model cadangan…');
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            if ($usageId) {
                Quota::cancel($usageId);
            }
            if ($userMessageId && ! $reuse) {
                if ($ids) {
                    $this->db->table('attachments')->where('message_id', $userMessageId)->update(['message_id' => null]);
                }
                $this->db->table('messages')->where('id', $userMessageId)->delete();
            }
            if ($isNew && $conv) {
                $this->db->table('conversations')->where('id', $conv['id'])->delete();
            }
            throw $e;
        }

        // Buat ulang / edit berhasil: buang jawaban lama (dan pesan sesudahnya) beserta berkasnya.
        if ($reuse) {
            $edited = ($ctx['editText'] ?? null) !== null && $ctx['editText'] !== $reuse['content'];
            $after = $this->db->table('messages')->select('id, role')->where('conversation_id', $conv['id'])->where('id >', $reuse['id'])->get()->getResultArray();
            if ($edited || in_array('user', array_column($after, 'role'), true)) {
                \App\Libraries\ContentAudit::archive((int) $conv['id'], $edited ? 'edit' : 'regenerate', array_map('intval', array_column($after, 'id')), $edited ? [(int) $reuse['id'] => (string) $reuse['content']] : []);
            }
            $this->deleteMessagesAfter((int) $conv['id'], (int) $reuse['id']);
            if (($ctx['editText'] ?? null) !== null) {
                $this->db->table('messages')->where('id', $reuse['id'])->update(['content' => $ctx['editText']]);
                if ($edited) {
                    \App\Libraries\ContentAudit::inspect($user, (int) $wsId, 'chat', (string) $ctx['editText'], ['conversation_id' => (int) $conv['id'], 'message_id' => (int) $reuse['id']]);
                }
            }
        }
        if ($usageId) {
            $this->db->table('token_usage')->where('id', $usageId)->update(['provider_id' => $model['pid'], 'model_id' => $model['id']]);
        }
        if ($stopped) {
            $format = '';
            // Jawaban parsial disimpan apa adanya (tanpa baris terakhir yang terpotong); penanda "dihentikan" ada di meta.
            $partialText = rtrim($result['content']);
            $cut = strrpos($partialText, "\n");
            if ($cut !== false && ! str_ends_with($partialText, '.') && preg_match('/^\s*(\||```)/', substr($partialText, $cut + 1))) {
                $partialText = rtrim(substr($partialText, 0, $cut));
            }
            $result['content'] = $partialText;
        }

        $answer = $result['content'];
        $content = $answer;
        $docFile = null;
        if (! empty($result['image'])) {
            $dir = UserStorage::dir((int) $user['id'], 'documents');
            $ext = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$result['image']['mime']];
            $stored = Util::token(20) . '.' . $ext;
            file_put_contents($dir . '/' . $stored, $result['image']['bytes']);
            $docFile = ['name' => UserStorage::fileName($conv['title'], 'gambar') . '.' . $ext, 'stored_name' => $stored, 'mime' => $result['image']['mime'], 'size' => strlen($result['image']['bytes']), 'kind' => 'image'];
        } elseif (! empty($result['sheet_doc'])) {
            $docFile = $result['sheet_doc'];
        } elseif ($format !== '' && \App\Libraries\DocSpec::enabled($format) && ($spec = $this->specDocument($ctx, $emit, $model, $answer, $format, $conv, $user, $result)) !== null) {
            [$docFile, $content] = $spec;
        } elseif ($format !== '') {
            try {
                if ($emit) {
                    $emit('status', 'Menyusun dokumen ' . strtoupper($format) . '…');
                }
                // Perpaduan warna yang diminta pengguna di pesannya ("pakai warna hijau dan emas") selalu dipakai.
                $colors = in_array($format, ['pptx', 'docx', 'xlsx'], true) ? \App\Libraries\Presentation::colorRequest($text) : '';
                $docFile = ['kind' => 'document'] + DocumentService::generate($format, $answer, $conv['title'], (int) $user['id'], $colors);
                $docFile['name'] = UserStorage::fileName($conv['title'], 'dokumen') . '.' . $format;
                $content = 'Dokumen ' . strtoupper($format) . " siap diunduh.\n\n" . $answer;
            } catch (\Throwable $e) {
                log_message('error', '[document] gagal membuat {f}: {err}', ['f' => $format, 'err' => $e->getMessage()]);
                $content = '_Dokumen ' . strtoupper($format) . " gagal dibuat; berikut isinya sebagai teks._\n\n" . $answer;
            }
        }
        $meta = $ctx['sources'] ? ['sources' => $ctx['sources'], 'queries' => $ctx['research_queries'] ?? []] : (isset($ctx['research_error']) ? ['research_error' => $ctx['research_error']] : []);
        if ($stopped) {
            $meta['stopped'] = true;
        }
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
            'skill' => $skill['code'] ?? null, 'sources' => $ctx['sources'], 'queries' => $ctx['research_queries'] ?? [], 'research_error' => self::researchNote($ctx['research_error'] ?? null, $user), 'quota' => Quota::status($fresh, $wsId), 'stopped' => $stopped,
            'model' => $model['name'], 'user_message_id' => $userMessageId, 'created_at' => Util::now()];
    }

    /** Catatan riset untuk tampilan: admin melihat penyebab teknis, pengguna biasa pesan umum. */
    /**
     * Mesin dokumen JSON: ambil blok docspec dari jawaban → rakit → periksa → minta AI memperbaiki masalah (maks.
     * office.spec_repairs putaran). null = tidak ada spesifikasi yang bisa dirakit (pakai mesin Markdown lama);
     * $answer lalu diganti teks tanpa blok JSON agar mesin lama tidak merender JSON mentah.
     *
     * @return array{0:array,1:string}|null [docFile, isi pesan]
     */
    private function specDocument(array $ctx, ?callable $emit, array $model, string &$answer, string $format, array $conv, array $user, array &$result): ?array
    {
        [$spec, $rest, $err] = \App\Libraries\DocSpec::extract($answer);
        if ($spec === null && $err === null) {
            return null;   // AI menjawab dengan Markdown biasa → mesin lama
        }
        $rounds = max(0, min(3, (int) Settings::get('office.spec_repairs')));
        $stored = Util::token(20) . '.' . $format;
        $path = UserStorage::dir((int) $user['id'], 'documents') . DIRECTORY_SEPARATOR . $stored;
        $colors = \App\Libraries\Presentation::colorRequest((string) $ctx['text']);
        $built = false;
        $found = 0;
        $problems = [];
        $lastReply = $answer;
        for ($round = 0; ; $round++) {
            if ($spec !== null) {
                if ($emit) {
                    $emit('status', $round === 0 ? 'Merakit & memeriksa dokumen ' . strtoupper($format) . '…' : 'Merakit ulang dokumen (perbaikan ' . $round . ')…');
                }
                try {
                    $problems = \App\Libraries\DocSpec::build($format, $spec, $path, (string) $conv['title'], $colors);
                    $built = is_file($path) && filesize($path) > 0;
                } catch (\Throwable $e) {
                    log_message('warning', '[docspec] gagal merakit {f}: {e}', ['f' => $format, 'e' => $e->getMessage()]);
                    $problems = ['Dokumen gagal dirakit: ' . mb_substr($e->getMessage(), 0, 200)];
                    $built = false;
                }
            } else {
                $problems = ['Blok docspec tidak bisa dibaca: ' . $err . '. Kirim ulang JSON yang valid dan lebih ringkas.'];
            }
            if ($round === 0) {
                $found = count($problems);
            }
            if (! $problems || $round >= $rounds) {
                break;
            }
            if ($emit) {
                $emit('status', 'Pemeriksaan menemukan ' . count($problems) . ' masalah, AI sedang memperbaiki…');
            }
            $msgs = $ctx['messages'];
            $msgs[] = ['role' => 'assistant', 'content' => mb_substr($lastReply, 0, 120000)];
            $msgs[] = ['role' => 'user', 'content' => \App\Libraries\DocSpec::repairPrompt($format, $problems)];
            try {
                $fix = ProviderClient::chat(self::providerOf($model), $model['upstream'], $msgs, $ctx['maxTokens'], 240);
            } catch (\Throwable $e) {
                log_message('warning', '[docspec] perbaikan gagal: {e}', ['e' => $e->getMessage()]);
                break;
            }
            foreach (['prompt_tokens', 'completion_tokens', 'total_tokens'] as $k) {
                if (isset($fix['usage'][$k])) {
                    $result['usage'][$k] = (int) ($result['usage'][$k] ?? 0) + (int) $fix['usage'][$k];
                }
            }
            [$newSpec, , $newErr] = \App\Libraries\DocSpec::extract((string) $fix['content']);
            if ($newSpec === null) {
                if ($spec !== null) {
                    break;   // perbaikan tidak terbaca: pertahankan versi yang sudah dirakit
                }
                $err = $newErr ?? 'tidak ada blok docspec';
                continue;
            }
            $spec = $newSpec;
            $lastReply = (string) $fix['content'];
        }
        if (! $built) {
            @unlink($path);
            $answer = $rest;

            return null;
        }
        $answer = $rest !== '' ? $rest : \App\Libraries\DocSpec::summary($format, $spec);
        $note = $found === 0 ? '_Diperiksa otomatis: tidak ditemukan masalah._'
            : ($problems ? '_Diperiksa otomatis: ' . ($found - count($problems) > 0 ? ($found - count($problems)) . ' masalah diperbaiki, ' : '') . count($problems) . " catatan tersisa:_\n" . implode("\n", array_map(static fn ($p) => '- ' . $p, array_slice($problems, 0, 6)))
                : '_Diperiksa otomatis: ' . $found . ' masalah ditemukan dan sudah diperbaiki._');
        $name = UserStorage::fileName($spec['title'] ?? $conv['title'], 'dokumen') . '.' . $format;

        return [['kind' => 'document', 'name' => $name, 'stored_name' => $stored, 'mime' => DocumentService::FORMATS[$format], 'size' => (int) filesize($path)],
            'Dokumen ' . strtoupper($format) . " siap diunduh.\n\n" . $answer . "\n\n" . $note];
    }

    /**
     * Tambah sheet rekap ke file Excel lampiran: profil struktur → spesifikasi dari AI (JSON, maks. 2 percobaan)
     * → tulis sheet berumus → simpan sebagai dokumen hasil. null = gagal (chat biasa dipakai sebagai cadangan).
     */
    private function sheetEdit(array $ctx, ?callable $emit, array $model): ?array
    {
        $att = $ctx['sheet_att'];
        try {
            if ($emit) {
                $emit('status', 'Membaca struktur file Excel…');
            }
            @set_time_limit(300);
            $book = \App\Libraries\SheetEditor::load(UserStorage::path((int) $att['user_id'], 'attachments', $att['stored_name']), (string) $att['original_name']);
            $profile = \App\Libraries\SheetEditor::profile($book);
            if (! $profile['sheets']) {
                throw new ApiException('File Excel kosong.', 422);
            }
            if ($emit) {
                $emit('status', 'Merancang rekap dari ' . count($profile['sheets']) . ' sheet…');
            }
            $msgs = [
                ['role' => 'system', 'content' => \App\Libraries\SheetEditor::specPrompt()],
                ['role' => 'user', 'content' => 'Permintaan pengguna: ' . $ctx['text'] . "\n\nStruktur workbook \"" . $att['original_name'] . "\":\n" . mb_substr($profile['text'], 0, 24000)],
            ];
            $spec = null;
            $usage = null;
            $err = '';
            for ($try = 0; $try < 2 && $spec === null; $try++) {
                $res = ProviderClient::chat(self::providerOf($model), $model['upstream'], $msgs, 2000, 90);
                $usage = $res['usage'] ?? $usage;
                try {
                    $spec = \App\Libraries\SheetEditor::parseSpec($res['content'], $profile);
                } catch (ApiException $e) {
                    $err = $e->getMessage();
                    $msgs[] = ['role' => 'assistant', 'content' => mb_substr($res['content'], 0, 3000)];
                    $msgs[] = ['role' => 'user', 'content' => 'Spesifikasi ditolak: ' . $err . ' Pakai huruf kolom dan nama sheet yang ada di struktur, lalu balas JSON saja.'];
                }
            }
            if ($spec === null) {
                throw new ApiException($err ?: 'Spesifikasi rekap gagal dibuat.', 502);
            }
            if ($emit) {
                $emit('status', 'Menulis sheet ' . $spec['sheet'] . '…');
            }
            $out = \App\Libraries\SheetEditor::apply($book, $spec, $profile);
            $stored = Util::token(20) . '.xlsx';
            $path = UserStorage::dir((int) $ctx['user']['id'], 'documents') . DIRECTORY_SEPARATOR . $stored;
            \App\Libraries\SheetEditor::save($book, $path);
            $book->disconnectWorksheets();
            chmod($path, 0640);
            $content = \App\Libraries\SheetEditor::markdown($out, $spec['note']);
            if ($emit) {
                $emit('delta', $content);
            }

            return ['content' => $content, 'usage' => $usage, 'sheet_doc' => ['kind' => 'document',
                'name' => UserStorage::fileName(pathinfo((string) $att['original_name'], PATHINFO_FILENAME), 'workbook') . '-' . UserStorage::fileName($out['sheet'], 'resume') . '.xlsx',
                'stored_name' => $stored, 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'size' => (int) filesize($path)]];
        } catch (\Throwable $e) {
            log_message('error', '[sheet] gagal menambah sheet ke {f}: {e}', ['f' => $att['original_name'] ?? '', 'e' => $e->getMessage()]);
            if ($emit) {
                $emit('status', 'Sheet otomatis gagal dibuat, menjawab biasa…');
            }

            return null;
        }
    }

    private static function researchNote(?string $error, array $user): ?string
    {
        if ($error === null || $error === '') {
            return null;
        }
        if (($user['role'] ?? '') === 'admin' || str_starts_with($error, 'Tidak ada hasil') || str_starts_with($error, 'Kuota riset')) {
            return $error;
        }

        return 'Pencarian web sedang tidak tersedia.';
    }

    private static function providerOf(array $model): array
    {
        return ['id' => $model['pid'], 'name' => $model['provider_name'], 'url' => $model['url'], 'api_key_enc' => $model['api_key_enc']];
    }

    private function markProvider(int $providerId, string $error): void
    {
        $this->db->table('providers')->where('id', $providerId)->update(['last_status' => 'error', 'last_error' => $error, 'last_checked_at' => Util::now()]);
    }

    /** Hapus pesan sesudah $afterId (beserta lampiran/dokumen di disk; baris anak ikut terhapus via FK CASCADE). */
    private function deleteMessagesAfter(int $conversationId, int $afterId): void
    {
        $ids = array_column($this->db->table('messages')->select('id')->where('conversation_id', $conversationId)->where('id >', $afterId)->get()->getResultArray(), 'id');
        if (! $ids) {
            return;
        }
        foreach ($this->db->table('attachments')->select('user_id, stored_name')->whereIn('message_id', $ids)->get()->getResultArray() as $r) {
            UserStorage::delete((int) $r['user_id'], 'attachments', $r['stored_name']);
        }
        foreach ($this->db->table('generated_documents')->select('user_id, stored_name')->whereIn('message_id', $ids)->get()->getResultArray() as $r) {
            UserStorage::delete((int) $r['user_id'], 'documents', $r['stored_name']);
        }
        $this->db->table('messages')->whereIn('id', $ids)->delete();
    }
}
