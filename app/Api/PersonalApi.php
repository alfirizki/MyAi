<?php

namespace App\Api;

use App\Libraries\ApiException;
use App\Libraries\Memory;
use App\Libraries\Notify;
use App\Libraries\Settings;
use App\Libraries\StorageQuota;
use App\Libraries\UserStorage;
use App\Libraries\Util;

/** Personalisasi AI (instruksi khusus, memori), template prompt, pusat notifikasi, dan status penyimpanan. */
class PersonalApi extends BaseApi
{
    private const MAX_PROMPTS = 200;

    public function profile(): array
    {
        $u = $this->user();

        return ['enabled' => (bool) Settings::get('ai.memory_enabled'), 'about' => (string) ($u['ai_about'] ?? ''), 'style' => (string) ($u['ai_style'] ?? ''),
            'memory_enabled' => (int) ($u['memory_enabled'] ?? 1) === 1, 'memories' => $this->memories((int) $u['id'])];
    }

    public function profileSave(): array
    {
        $u = $this->user();
        $about = trim($this->str('about', 1500));
        $style = trim($this->str('style', 1500));
        $data = ['ai_about' => $about !== '' ? $about : null, 'ai_style' => $style !== '' ? $style : null, 'updated_at' => Util::now()];
        if (($m = $this->bool('memory_enabled')) !== null) {
            $data['memory_enabled'] = $m ? 1 : 0;
        }
        $this->db->table('users')->where('id', $u['id'])->update($data);

        return ['ok' => true];
    }

    public function memoryList(): array
    {
        return ['memories' => $this->memories((int) $this->user()['id'])];
    }

    public function memorySave(): array
    {
        $u = $this->user();
        $content = trim($this->str('content', Memory::MAX_LEN));
        if ($content === '') {
            throw new ApiException('Isi memori tidak boleh kosong.', 422, ['field' => 'content']);
        }
        $id = (int) $this->int('id', 0);
        if ($id > 0) {
            $this->db->table('user_memories')->where(['id' => $id, 'user_id' => $u['id']])->update(['content' => $content, 'updated_at' => Util::now()]);
            if (! $this->db->affectedRows() && ! $this->db->table('user_memories')->where(['id' => $id, 'user_id' => $u['id']])->countAllResults()) {
                throw new ApiException('Memori tidak ditemukan.', 404);
            }
        } else {
            $id = (int) Memory::add((int) $u['id'], $content);
        }

        return ['ok' => true, 'id' => $id, 'memories' => $this->memories((int) $u['id'])];
    }

    public function memoryDelete(): array
    {
        $u = $this->user();
        $this->db->table('user_memories')->where(['id' => (int) $this->int('id', 0), 'user_id' => $u['id']])->delete();

        return ['ok' => true, 'memories' => $this->memories((int) $u['id'])];
    }

    public function memoryClear(): array
    {
        $u = $this->user();
        $this->db->table('user_memories')->where('user_id', $u['id'])->delete();

        return ['ok' => true, 'deleted' => $this->db->affectedRows()];
    }

    private function memories(int $uid): array
    {
        return array_map(static fn ($r) => ['id' => (int) $r['id'], 'content' => $r['content'], 'source' => $r['source'], 'updated_at' => $r['updated_at']],
            $this->db->table('user_memories')->where('user_id', $uid)->orderBy('updated_at', 'DESC')->get()->getResultArray());
    }

    // ---- Template prompt ----

    public function promptList(): array
    {
        $u = $this->user();
        $rows = $this->db->table('prompt_templates')->where('user_id', $u['id'])->orderBy('uses', 'DESC')->orderBy('title')->get()->getResultArray();

        return ['prompts' => array_map(static fn ($r) => ['id' => (int) $r['id'], 'title' => $r['title'], 'body' => $r['body'], 'uses' => (int) $r['uses'], 'updated_at' => $r['updated_at']], $rows)];
    }

    public function promptSave(): array
    {
        $u = $this->user();
        $title = trim($this->str('title', 120));
        $body = trim($this->str('body', 8000));
        if ($title === '') {
            throw new ApiException('Judul template wajib diisi.', 422, ['field' => 'title']);
        }
        if ($body === '') {
            throw new ApiException('Isi template wajib diisi.', 422, ['field' => 'body']);
        }
        $id = (int) $this->int('id', 0);
        if ($id > 0) {
            if (! $this->db->table('prompt_templates')->where(['id' => $id, 'user_id' => $u['id']])->countAllResults()) {
                throw new ApiException('Template tidak ditemukan.', 404);
            }
            $this->db->table('prompt_templates')->where('id', $id)->update(['title' => $title, 'body' => $body, 'updated_at' => Util::now()]);
        } else {
            if ($this->db->table('prompt_templates')->where('user_id', $u['id'])->countAllResults() >= self::MAX_PROMPTS) {
                throw new ApiException('Maksimal ' . self::MAX_PROMPTS . ' template.', 422);
            }
            $this->db->table('prompt_templates')->insert(['user_id' => $u['id'], 'title' => $title, 'body' => $body, 'uses' => 0, 'created_at' => Util::now(), 'updated_at' => Util::now()]);
            $id = (int) $this->db->insertID();
        }

        return ['ok' => true, 'id' => $id] + $this->promptList();
    }

    public function promptDelete(): array
    {
        $u = $this->user();
        $this->db->table('prompt_templates')->where(['id' => (int) $this->int('id', 0), 'user_id' => $u['id']])->delete();

        return ['ok' => true] + $this->promptList();
    }

    public function promptUse(): array
    {
        $u = $this->user();
        $this->db->query('UPDATE prompt_templates SET uses = uses + 1 WHERE id = ? AND user_id = ?', [(int) $this->int('id', 0), $u['id']]);

        return ['ok' => true];
    }

    // ---- Notifikasi ----

    public function notifications(): array
    {
        $u = $this->user();

        return ['items' => Notify::feed($u, 40), 'unread' => Notify::unread($u), 'banners' => array_values(array_filter(Notify::announcements($u), static fn ($a) => ! $a['dismissed']))];
    }

    public function notificationRead(): array
    {
        $u = $this->user();
        $keys = $this->input['keys'] ?? [];
        if (! is_array($keys) || count($keys) > 200) {
            throw new ApiException('Input tidak valid.', 422);
        }
        Notify::markRead($u, array_map('strval', $keys), (bool) $this->bool('all'));

        return ['ok' => true, 'unread' => Notify::unread($u)];
    }

    public function announcementDismiss(): array
    {
        $u = $this->user();
        Notify::dismiss($u, (int) $this->int('id', 0));

        return ['ok' => true, 'unread' => Notify::unread($u)];
    }

    public function storage(): array
    {
        $u = $this->user();
        $ws = $this->workspace();

        return StorageQuota::status((int) $u['id'], (int) $ws['id']) + ['breakdown' => UserStorage::usage((int) $u['id'])];
    }
}
