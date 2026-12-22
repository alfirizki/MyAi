<?php

namespace App\Api;

use App\Libraries\ApiException;
use App\Libraries\Audit;
use App\Libraries\ContentAudit;
use App\Libraries\Settings;
use App\Libraries\Util;

/**
 * Audit konten (khusus admin): melihat percakapan & prompt API per pengguna dan keseluruhan, penanda indikasi
 * kejahatan siber, arsip yang dihapus pengguna, dan ekspor bukti.
 *
 * Pengaman: admin harus membuka "sesi audit" dengan kata sandi + alasan (berlaku 60 menit), dan setiap akses
 * ke isi konten dicatat di audit log admin beserta alasannya.
 */
class ContentAuditApi extends BaseApi
{
    private const SESSION_TTL = 3600;
    private const PER = 20;
    private const FLAG_STATUS = ['open', 'reviewed', 'dismissed', 'escalated'];

    public function status(): array
    {
        $this->user();

        return ['session' => $this->session(), 'settings' => $this->settingsView()];
    }

    public function start(): array
    {
        $admin = $this->user();
        $this->requirePassword($admin, $this->str('password', 1024));
        $reason = trim($this->str('reason', 300));
        if (mb_strlen($reason) < 10) {
            throw new ApiException('Tuliskan alasan audit minimal 10 karakter (mis. nomor laporan atau dugaan pelanggaran).', 422);
        }
        $until = time() + self::SESSION_TTL;
        session()->set('caudit', ['until' => $until, 'reason' => $reason, 'admin' => (int) $admin['id']]);
        Audit::log((int) $admin['id'], 'content_audit_start', null, null, ['reason' => $reason]);

        return ['session' => $this->session()];
    }

    public function end(): array
    {
        $admin = $this->user();
        if (session()->get('caudit')) {
            Audit::log((int) $admin['id'], 'content_audit_end');
        }
        session()->remove('caudit');

        return ['session' => null];
    }

    public function overview(): array
    {
        $admin = $this->guard();
        $days = in_array((int) $this->int('days', 30), [7, 30, 90], true) ? (int) $this->int('days', 30) : 30;
        $since = Util::now(-$days * 86400);
        $db = $this->db;
        $msgs = $db->table('messages m')->join('conversations c', 'c.id = m.conversation_id')->where('m.role', 'user')->where('m.created_at >=', $since);
        $top = $db->query("SELECT u.id, u.email, COUNT(*) AS prompts, MAX(m.created_at) AS last_at,
                (SELECT COUNT(*) FROM content_flags f WHERE f.user_id = u.id AND f.status IN ('open','escalated')) AS open_flags
            FROM messages m JOIN conversations c ON c.id = m.conversation_id JOIN users u ON u.id = c.user_id
            WHERE m.role = 'user' AND m.created_at >= ? GROUP BY u.id, u.email ORDER BY prompts DESC LIMIT 8", [$since])->getResultArray();
        $flagged = $db->query("SELECT user_id, user_email, COUNT(*) AS flags, MAX(created_at) AS last_at FROM content_flags
            WHERE status IN ('open','escalated') GROUP BY user_id, user_email ORDER BY flags DESC LIMIT 8")->getResultArray();
        $this->log($admin, 'overview', null, null, ['days' => $days]);

        return [
            'days' => $days,
            'totals' => [
                'users' => (int) (clone $msgs)->select('COUNT(DISTINCT c.user_id) AS n')->get()->getRow()->n,
                'conversations' => $db->table('conversations')->where('updated_at >=', $since)->countAllResults(),
                'prompts' => (clone $msgs)->countAllResults(),
                'api_prompts' => $db->table('api_request_logs')->where('created_at >=', $since)->where('prompt_text IS NOT NULL')->countAllResults(),
                'flags_open' => $db->table('content_flags')->where('status', 'open')->countAllResults(),
                'flags_escalated' => $db->table('content_flags')->where('status', 'escalated')->countAllResults(),
                'archived' => $db->table('conversation_archive')->where('created_at >=', $since)->countAllResults(),
                'moderation_blocks' => $db->table('moderation_events')->where('created_at >=', $since)->countAllResults(),
            ],
            'top_users' => array_map(static fn ($r) => ['id' => (int) $r['id'], 'email' => $r['email'], 'prompts' => (int) $r['prompts'], 'open_flags' => (int) $r['open_flags'], 'last_at' => $r['last_at']], $top),
            'flagged_users' => array_map(static fn ($r) => ['id' => (int) $r['user_id'], 'email' => $r['user_email'], 'flags' => (int) $r['flags'], 'last_at' => $r['last_at']], $flagged),
        ];
    }

    public function users(): array
    {
        $admin = $this->guard();
        $page = max(1, (int) $this->int('page', 1));
        $q = trim($this->str('q', 190));
        $sql = "SELECT u.id, u.email, u.role, u.active, u.created_at,
                (SELECT COUNT(*) FROM conversations c WHERE c.user_id = u.id) AS conversations,
                (SELECT COUNT(*) FROM messages m JOIN conversations c ON c.id = m.conversation_id WHERE c.user_id = u.id AND m.role = 'user') AS prompts,
                (SELECT COUNT(*) FROM api_request_logs l WHERE l.user_id = u.id) AS api_requests,
                (SELECT COUNT(*) FROM content_flags f WHERE f.user_id = u.id AND f.status IN ('open','escalated')) AS open_flags,
                (SELECT MAX(c.updated_at) FROM conversations c WHERE c.user_id = u.id) AS last_chat
            FROM users u" . ($q !== '' ? ' WHERE u.email LIKE ?' : '') . ' ORDER BY open_flags DESC, last_chat IS NULL, last_chat DESC, u.id DESC LIMIT ? OFFSET ?';
        $params = $q !== '' ? ['%' . $this->db->escapeLikeString($q) . '%'] : [];
        $rows = $this->db->query($sql, [...$params, self::PER + 1, ($page - 1) * self::PER])->getResultArray();
        $this->log($admin, 'users', null, null, ['q' => $q]);

        return ['page' => $page, 'has_more' => count($rows) > self::PER, 'items' => array_map(static fn ($r) => [
            'id' => (int) $r['id'], 'email' => $r['email'], 'role' => $r['role'], 'active' => (bool) $r['active'], 'created_at' => $r['created_at'],
            'conversations' => (int) $r['conversations'], 'prompts' => (int) $r['prompts'], 'api_requests' => (int) $r['api_requests'],
            'open_flags' => (int) $r['open_flags'], 'last_chat' => $r['last_chat'],
        ], array_slice($rows, 0, self::PER))];
    }

    public function userDetail(): array
    {
        $admin = $this->guard();
        $id = (int) $this->int('user_id', 0);
        $user = $this->db->table('users')->select('id, email, role, active, created_at, email_verified_at, totp_enabled')->where('id', $id)->get()->getRowArray();
        $email = $user['email'] ?? ($this->db->table('content_flags')->select('user_email')->where('user_id', $id)->get()->getRow()->user_email
            ?? $this->db->table('conversation_archive')->select('user_email')->where('user_id', $id)->get()->getRow()->user_email ?? null);
        if ($email === null) {
            throw new ApiException('Pengguna tidak ditemukan.', 404);
        }
        $convs = $this->db->query("SELECT c.id, c.uuid, c.title, c.created_at, c.updated_at, c.archived,
                (SELECT COUNT(*) FROM messages m WHERE m.conversation_id = c.id) AS messages,
                (SELECT COUNT(*) FROM content_flags f WHERE f.conversation_id = c.id AND f.source = 'chat') AS flags
            FROM conversations c WHERE c.user_id = ? ORDER BY c.updated_at DESC LIMIT 300", [$id])->getResultArray();
        $archive = $this->db->table('conversation_archive')->select('id, title, reason, message_count, created_at, purge_at')->where('user_id', $id)->orderBy('id', 'DESC')->limit(100)->get()->getResultArray();
        $logins = $this->db->table('login_history')->select('ip, device, outcome, created_at')->where('user_id', $id)->orderBy('id', 'DESC')->limit(10)->get()->getResultArray();
        $moderation = $this->db->table('moderation_events')->select('source, category, action, excerpt, created_at')->where('user_id', $id)->orderBy('id', 'DESC')->limit(50)->get()->getResultArray();
        $this->log($admin, 'user', 'user', $id);

        return [
            'user' => $user ? ['id' => (int) $user['id'], 'email' => $user['email'], 'role' => $user['role'], 'active' => (bool) $user['active'], 'created_at' => $user['created_at'],
                'verified' => $user['email_verified_at'] !== null, 'totp' => (bool) $user['totp_enabled'], 'deleted' => false]
                : ['id' => $id, 'email' => $email, 'deleted' => true],
            'conversations' => array_map(static fn ($c) => ['id' => (int) $c['id'], 'uuid' => $c['uuid'], 'title' => $c['title'], 'created_at' => $c['created_at'],
                'updated_at' => $c['updated_at'], 'archived' => (bool) $c['archived'], 'messages' => (int) $c['messages'], 'flags' => (int) $c['flags']], $convs),
            'archive' => array_map(static fn ($a) => ['id' => (int) $a['id'], 'title' => $a['title'], 'reason' => $a['reason'], 'messages' => (int) $a['message_count'],
                'created_at' => $a['created_at'], 'purge_at' => $a['purge_at']], $archive),
            'logins' => $logins,
            'moderation' => $moderation,
            'api_requests' => $this->db->table('api_request_logs')->where('user_id', $id)->countAllResults(),
        ];
    }

    /** Isi lengkap satu percakapan aktif (id) atau arsip (archive_id). */
    public function conversation(): array
    {
        $admin = $this->guard();
        $archiveId = (int) $this->int('archive_id', 0);
        $id = (int) $this->int('id', 0);
        if ($archiveId === 0 && $id > 0 && ! $this->db->table('conversations')->where('id', $id)->countAllResults()) {
            // Percakapan sudah dihapus pengguna: tampilkan salinan terakhir di arsip audit.
            $archiveId = (int) ($this->db->table('conversation_archive')->select('id')->where('conversation_id', $id)->whereIn('reason', ['delete', 'account_delete'])
                ->orderBy('id', 'DESC')->get()->getRow()->id ?? 0);
        }
        if ($archiveId > 0) {
            $a = $this->db->table('conversation_archive')->where('id', $archiveId)->get()->getRowArray();
            if (! $a) {
                throw new ApiException('Arsip tidak ditemukan atau sudah melewati masa simpan.', 404);
            }
            $payload = json_decode((string) $a['payload'], true) ?: [];
            $this->log($admin, 'archive', 'user', (int) $a['user_id'], ['archive_id' => $archiveId]);

            return ['conversation' => ['title' => $a['title'], 'user_id' => (int) $a['user_id'], 'email' => $a['user_email'], 'archived_reason' => $a['reason'],
                'archived_at' => $a['created_at'], 'purge_at' => $a['purge_at']],
                'messages' => $this->messagesView($payload['messages'] ?? [], $payload['attachments'] ?? [], [])];
        }
        $conv = $this->db->table('conversations c')->select('c.*, u.email')->join('users u', 'u.id = c.user_id')->where('c.id', $id)->get()->getRowArray();
        if (! $conv) {
            throw new ApiException('Percakapan tidak ditemukan (dihapus dan tidak ada salinan di arsip).', 404);
        }
        $messages = $this->db->table('messages m')->select('m.id, m.role, m.content, m.created_at, m.skill_code, md.name AS model')
            ->join('models md', 'md.id = m.model_id', 'left')->where('m.conversation_id', $id)->orderBy('m.id')->get()->getResultArray();
        $ids = array_column($messages, 'id') ?: [0];
        $files = $this->db->table('attachments')->select('message_id, original_name, mime, size')->whereIn('message_id', $ids)->get()->getResultArray();
        $flags = $this->db->table('content_flags')->select('message_id, keywords, status')->where('source', 'chat')->whereIn('message_id', $ids)->get()->getResultArray();
        $this->log($admin, 'conversation', 'user', (int) $conv['user_id'], ['conversation_id' => $id]);

        return ['conversation' => ['id' => (int) $conv['id'], 'title' => $conv['title'], 'user_id' => (int) $conv['user_id'], 'email' => $conv['email'],
            'created_at' => $conv['created_at'], 'updated_at' => $conv['updated_at']],
            'messages' => $this->messagesView($messages, $files, $flags)];
    }

    public function apiLogs(): array
    {
        $admin = $this->guard();
        $page = max(1, (int) $this->int('page', 1));
        $userId = (int) $this->int('user_id', 0);
        $q = $this->db->table('api_request_logs l')->select('l.id, l.user_id, l.endpoint, l.model, l.status, l.ip, l.request_id, l.created_at, l.prompt_text, l.response_text, u.email, k.name AS key_name, k.key_prefix')
            ->join('users u', 'u.id = l.user_id')->join('api_keys k', 'k.id = l.api_key_id');
        if ($userId > 0) {
            $q->where('l.user_id', $userId);
        }
        if ($this->bool('flagged')) {
            $q->where('EXISTS (SELECT 1 FROM content_flags f WHERE f.api_log_id = l.id)', null, false);
        }
        $rows = $q->orderBy('l.id', 'DESC')->limit(self::PER + 1, ($page - 1) * self::PER)->get()->getResultArray();
        $ids = array_column($rows, 'id') ?: [0];
        $flags = array_column($this->db->table('content_flags')->select('api_log_id, keywords')->whereIn('api_log_id', $ids)->get()->getResultArray(), 'keywords', 'api_log_id');
        $this->log($admin, 'api_logs', $userId ? 'user' : null, $userId ?: null);

        return ['page' => $page, 'has_more' => count($rows) > self::PER, 'stored' => (bool) Settings::get('api.store_prompts'),
            'items' => array_map(static fn ($r) => ['id' => (int) $r['id'], 'user_id' => (int) $r['user_id'], 'email' => $r['email'], 'endpoint' => $r['endpoint'],
                'model' => $r['model'], 'status' => (int) $r['status'], 'ip' => $r['ip'], 'request_id' => $r['request_id'], 'created_at' => $r['created_at'],
                'key' => $r['key_name'] . ' (' . $r['key_prefix'] . '…)', 'prompt' => $r['prompt_text'], 'response' => $r['response_text'], 'flag' => $flags[$r['id']] ?? null],
                array_slice($rows, 0, self::PER))];
    }

    public function search(): array
    {
        $admin = $this->guard();
        $term = trim($this->str('q', 200));
        if (mb_strlen($term) < 2) {
            throw new ApiException('Kata pencarian minimal 2 karakter.', 422);
        }
        $source = in_array($this->str('source', 10), ['chat', 'api', 'archive'], true) ? $this->str('source', 10) : 'chat';
        $page = max(1, (int) $this->int('page', 1));
        $userId = (int) $this->int('user_id', 0);
        $from = $this->dateParam('from');
        $to = $this->dateParam('to');
        $like = $term;
        $items = [];
        if ($source === 'chat') {
            $q = $this->db->table('messages m')->select('m.id, m.role, m.content AS text, m.created_at, c.id AS conversation_id, c.title, c.user_id, u.email')
                ->join('conversations c', 'c.id = m.conversation_id')->join('users u', 'u.id = c.user_id')->like('m.content', $like);
            $this->range($q, 'm.created_at', $from, $to);
            if ($userId) {
                $q->where('c.user_id', $userId);
            }
            if (! $this->bool('include_ai')) {
                $q->where('m.role', 'user');
            }
            $rows = $q->orderBy('m.id', 'DESC')->limit(self::PER + 1, ($page - 1) * self::PER)->get()->getResultArray();
        } elseif ($source === 'api') {
            $q = $this->db->table('api_request_logs l')->select('l.id, l.prompt_text AS text, l.response_text, l.created_at, l.endpoint, l.user_id, u.email')
                ->join('users u', 'u.id = l.user_id')->groupStart()->like('l.prompt_text', $like)->orLike('l.response_text', $like)->groupEnd();
            $this->range($q, 'l.created_at', $from, $to);
            if ($userId) {
                $q->where('l.user_id', $userId);
            }
            $rows = $q->orderBy('l.id', 'DESC')->limit(self::PER + 1, ($page - 1) * self::PER)->get()->getResultArray();
        } else {
            $q = $this->db->table('conversation_archive a')->select('a.id, a.payload AS text, a.created_at, a.title, a.reason, a.user_id, a.user_email AS email')->like('a.payload', $like);
            $this->range($q, 'a.created_at', $from, $to);
            if ($userId) {
                $q->where('a.user_id', $userId);
            }
            $rows = $q->orderBy('a.id', 'DESC')->limit(self::PER + 1, ($page - 1) * self::PER)->get()->getResultArray();
        }
        foreach (array_slice($rows, 0, self::PER) as $r) {
            $text = (string) $r['text'];
            if ($source === 'archive') {
                $text = implode("\n", array_map(static fn ($m) => (string) ($m['content'] ?? ''), json_decode($text, true)['messages'] ?? []));
            } elseif ($source === 'api' && mb_stripos($text, $term) === false) {
                $text = (string) $r['response_text'];
            }
            $items[] = ['source' => $source, 'id' => (int) $r['id'], 'user_id' => (int) $r['user_id'], 'email' => $r['email'], 'created_at' => $r['created_at'],
                'title' => $r['title'] ?? ($source === 'api' ? '/v1/' . $r['endpoint'] : null), 'role' => $r['role'] ?? null, 'reason' => $r['reason'] ?? null,
                'conversation_id' => isset($r['conversation_id']) ? (int) $r['conversation_id'] : null,
                'snippet' => ContentAudit::excerpt($text, [mb_strtolower($term)], 320)];
        }
        $this->log($admin, 'search', $userId ? 'user' : null, $userId ?: null, ['q' => $term, 'source' => $source]);

        return ['page' => $page, 'has_more' => count($rows) > self::PER, 'items' => $items];
    }

    public function flags(): array
    {
        $admin = $this->guard();
        $page = max(1, (int) $this->int('page', 1));
        $q = $this->db->table('content_flags f')->select('f.*, r.email AS reviewer')->join('users r', 'r.id = f.reviewed_by', 'left');
        $status = $this->str('status', 12);
        if ($status === 'active') {
            $q->whereIn('f.status', ['open', 'escalated']);
        } elseif (in_array($status, self::FLAG_STATUS, true)) {
            $q->where('f.status', $status);
        }
        if ($uid = (int) $this->int('user_id', 0)) {
            $q->where('f.user_id', $uid);
        }
        $total = (clone $q)->countAllResults(false);
        $rows = $q->orderBy('f.id', 'DESC')->limit(self::PER + 1, ($page - 1) * self::PER)->get()->getResultArray();
        $this->log($admin, 'flags', $uid ? 'user' : null, $uid ?: null, ['status' => $status]);

        return ['page' => $page, 'total' => $total, 'has_more' => count($rows) > self::PER, 'items' => array_map(static fn ($r) => [
            'id' => (int) $r['id'], 'user_id' => (int) $r['user_id'], 'email' => $r['user_email'], 'source' => $r['source'],
            'conversation_id' => $r['conversation_id'] ? (int) $r['conversation_id'] : null, 'api_log_id' => $r['api_log_id'] ? (int) $r['api_log_id'] : null,
            'keywords' => $r['keywords'], 'excerpt' => $r['excerpt'], 'status' => $r['status'], 'note' => $r['note'], 'reviewer' => $r['reviewer'],
            'reviewed_at' => $r['reviewed_at'], 'created_at' => $r['created_at'],
        ], array_slice($rows, 0, self::PER))];
    }

    public function flagUpdate(): array
    {
        $admin = $this->guard();
        $id = (int) $this->int('id', 0);
        $status = $this->str('status', 12);
        if (! in_array($status, self::FLAG_STATUS, true)) {
            throw new ApiException('Status tidak dikenal.', 422);
        }
        $flag = $this->db->table('content_flags')->where('id', $id)->get()->getRowArray();
        if (! $flag) {
            throw new ApiException('Penanda tidak ditemukan.', 404);
        }
        $note = trim($this->str('note', 500));
        $this->db->table('content_flags')->where('id', $id)->update(['status' => $status, 'note' => $note !== '' ? $note : $flag['note'],
            'reviewed_by' => (int) $admin['id'], 'reviewed_at' => Util::now()]);
        Audit::log((int) $admin['id'], 'content_flag_' . $status, 'user', (int) $flag['user_id'], ['flag_id' => $id, 'note' => $note, 'reason' => $this->session()['reason'] ?? null]);

        return ['ok' => true];
    }

    /** Pindai ulang pesan & prompt API dalam N hari terakhir dengan daftar kata kunci saat ini. */
    public function rescan(): array
    {
        $admin = $this->guard();
        $days = min(365, max(1, (int) $this->int('days', 30)));
        $since = Util::now(-$days * 86400);
        $keywords = ContentAudit::keywords();
        $found = 0;
        $scanned = 0;
        $lastId = 0;
        do {
            $rows = $this->db->table('messages m')->select('m.id, m.content, c.id AS cid, c.workspace_id, u.id AS uid, u.email')
                ->join('conversations c', 'c.id = m.conversation_id')->join('users u', 'u.id = c.user_id')
                ->where('m.role', 'user')->where('m.created_at >=', $since)->where('m.id >', $lastId)->orderBy('m.id')->limit(500)->get()->getResultArray();
            foreach ($rows as $r) {
                $lastId = (int) $r['id'];
                $scanned++;
                if (ContentAudit::match((string) $r['content'], $keywords)
                    && ContentAudit::inspect(['id' => $r['uid'], 'email' => $r['email']], (int) $r['workspace_id'], 'chat', (string) $r['content'], ['conversation_id' => (int) $r['cid'], 'message_id' => (int) $r['id']])) {
                    $found++;
                }
            }
        } while (count($rows) === 500 && $scanned < 50000);
        $lastId = 0;
        do {
            $rows = $this->db->table('api_request_logs l')->select('l.id, l.prompt_text, l.workspace_id, u.id AS uid, u.email')->join('users u', 'u.id = l.user_id')
                ->where('l.created_at >=', $since)->where('l.prompt_text IS NOT NULL')->where('l.id >', $lastId)->orderBy('l.id')->limit(500)->get()->getResultArray();
            foreach ($rows as $r) {
                $lastId = (int) $r['id'];
                $scanned++;
                $text = ContentAudit::userOnly((string) $r['prompt_text']);
                if (ContentAudit::match($text, $keywords)
                    && ContentAudit::inspect(['id' => $r['uid'], 'email' => $r['email']], (int) $r['workspace_id'], 'api', $text, ['api_log_id' => (int) $r['id']])) {
                    $found++;
                }
            }
        } while (count($rows) === 500 && $scanned < 100000);
        Audit::log((int) $admin['id'], 'content_audit_rescan', null, null, ['days' => $days, 'scanned' => $scanned, 'new_flags' => $found]);

        return ['scanned' => $scanned, 'new_flags' => $found];
    }

    /** Ekspor seluruh data konten satu pengguna (JSON) sebagai bukti. */
    public function export(): array
    {
        $admin = $this->guard();
        $id = (int) $this->int('user_id', 0);
        $detail = $this->userDetail();
        $convs = [];
        foreach ($detail['conversations'] as $c) {
            $messages = $this->db->table('messages m')->select('m.id, m.role, m.content, m.created_at, md.name AS model')->join('models md', 'md.id = m.model_id', 'left')
                ->where('m.conversation_id', $c['id'])->orderBy('m.id')->get()->getResultArray();
            $convs[] = $c + ['messages' => $messages];
        }
        $archive = array_map(static fn ($a) => ['id' => (int) $a['id'], 'title' => $a['title'], 'reason' => $a['reason'], 'created_at' => $a['created_at'],
            'content' => json_decode((string) $a['payload'], true)], $this->db->table('conversation_archive')->where('user_id', $id)->orderBy('id')->get()->getResultArray());
        $api = $this->db->table('api_request_logs')->select('id, endpoint, model, status, ip, request_id, created_at, prompt_text, response_text')
            ->where('user_id', $id)->orderBy('id')->limit(5000)->get()->getResultArray();
        $flags = $this->db->table('content_flags')->where('user_id', $id)->orderBy('id')->get()->getResultArray();
        $session = $this->session();
        Audit::log((int) $admin['id'], 'content_audit_export', 'user', $id, ['reason' => $session['reason'] ?? null, 'conversations' => count($convs), 'api' => count($api)]);

        return ['export' => [
            'generated_at' => gmdate('c'), 'generated_by' => $admin['email'], 'reason' => $session['reason'] ?? null, 'app' => Util::appName(),
            'user' => $detail['user'], 'logins' => $detail['logins'], 'moderation' => $detail['moderation'], 'flags' => $flags,
            'conversations' => $convs, 'deleted_conversations' => $archive, 'api_requests' => $api,
        ]];
    }

    /* ---------------------------------------------------------------- helpers */

    private function guard(): array
    {
        $admin = $this->user();
        $s = session()->get('caudit');
        if (! is_array($s) || ($s['until'] ?? 0) < time() || (int) ($s['admin'] ?? 0) !== (int) $admin['id']) {
            session()->remove('caudit');
            throw new ApiException('Sesi audit belum dibuka atau sudah berakhir. Masukkan kata sandi dan alasan audit.', 403, ['code' => 'audit_session_required']);
        }

        return $admin;
    }

    private function session(): ?array
    {
        $s = session()->get('caudit');
        if (! is_array($s) || ($s['until'] ?? 0) < time()) {
            return null;
        }

        return ['until' => gmdate('Y-m-d H:i:s', (int) $s['until']), 'reason' => $s['reason']];
    }

    private function settingsView(): array
    {
        return ['archive_days' => (int) Settings::get('audit.archive_days'), 'store_api_prompts' => (bool) Settings::get('api.store_prompts'),
            'api_log_days' => (int) Settings::get('api.log_days'), 'flag_alert' => (bool) Settings::get('audit.flag_alert'),
            'keywords' => count(ContentAudit::keywords()), 'custom_keywords' => trim((string) Settings::get('audit.keywords')) !== ''];
    }

    private function log(array $admin, string $what, ?string $type, ?int $id, array $extra = []): void
    {
        Audit::log((int) $admin['id'], 'content_audit_view', $type, $id, ['view' => $what, 'reason' => $this->session()['reason'] ?? null] + $extra);
    }

    private function messagesView(array $messages, array $files, array $flags): array
    {
        $byMsg = [];
        foreach ($files as $f) {
            $byMsg[(int) $f['message_id']][] = ['name' => $f['original_name'], 'mime' => $f['mime'], 'size' => (int) $f['size']];
        }
        $flagBy = array_column($flags, null, 'message_id');

        return array_map(static fn ($m) => ['id' => (int) $m['id'], 'role' => $m['role'], 'content' => (string) $m['content'], 'created_at' => $m['created_at'] ?? null,
            'model' => $m['model'] ?? null, 'skill' => $m['skill_code'] ?? null, 'note' => $m['note'] ?? null, 'attachments' => $byMsg[(int) $m['id']] ?? [],
            'flag' => isset($flagBy[$m['id']]) ? $flagBy[$m['id']]['keywords'] : null], $messages);
    }

    private function dateParam(string $key): ?string
    {
        $v = $this->str($key, 10);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
    }

    private function range($q, string $col, ?string $from, ?string $to): void
    {
        if ($from) {
            $q->where($col . ' >=', $from . ' 00:00:00');
        }
        if ($to) {
            $q->where($col . ' <=', $to . ' 23:59:59');
        }
    }
}
