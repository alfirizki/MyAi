<?php

namespace App\Api;

use App\Libraries\ApiException;
use App\Libraries\Entitlements;
use App\Libraries\Knowledge;
use App\Libraries\RateLimiter;
use App\Libraries\Util;

/**
 * Proyek: kelompok percakapan dengan instruksi bersama dan basis pengetahuan (file) sendiri.
 * Proyek milik pribadi pengguna (tidak dibagikan ke anggota workspace).
 */
class ProjectApi extends BaseApi
{
    public const COLORS = ['indigo', 'blue', 'teal', 'green', 'amber', 'orange', 'rose', 'violet', 'slate'];

    private function project(bool $required = true): ?array
    {
        $uuid = strtolower($this->str('uuid', 36));
        $row = $uuid !== '' && Util::isUuid($uuid) ? $this->db->table('projects')->where(['uuid' => $uuid, 'user_id' => $this->user()['id']])->get()->getRowArray() : null;
        if (! $row && $required) {
            throw new ApiException('Proyek tidak ditemukan.', 404);
        }

        return $row;
    }

    private function view(array $p, array $stats = []): array
    {
        return ['uuid' => $p['uuid'], 'name' => $p['name'], 'description' => $p['description'], 'instructions' => $p['instructions'], 'color' => $p['color'],
            'conversations' => (int) ($stats['conversations'] ?? 0), 'files' => (int) ($stats['files'] ?? 0), 'updated_at' => $p['updated_at'], 'created_at' => $p['created_at']];
    }

    public function list(): array
    {
        $u = $this->user();
        $rows = $this->db->query('SELECT p.*, (SELECT COUNT(*) FROM conversations c WHERE c.project_id = p.id) AS conversations,
            (SELECT COUNT(*) FROM project_files f WHERE f.project_id = p.id) AS files FROM projects p WHERE p.user_id = ? ORDER BY p.updated_at DESC', [$u['id']])->getResultArray();
        $ws = $this->workspace();
        $f = Entitlements::feature((int) $ws['id'], 'projects');

        return ['projects' => array_map(fn ($p) => $this->view($p, $p), $rows), 'limit' => $f['enabled'] ? $f['limit'] : 0, 'colors' => self::COLORS];
    }

    public function get(): array
    {
        $p = $this->project();
        $files = $this->db->table('project_files')->select('id, name, mime, size, chars, chunks, ocr_used, created_at')->where('project_id', $p['id'])->orderBy('id', 'DESC')->get()->getResultArray();
        $convs = $this->db->table('conversations')->select('uuid, title, updated_at')->where('project_id', $p['id'])->orderBy('updated_at', 'DESC')->limit(50)->get()->getResultArray();

        return ['project' => $this->view($p, ['conversations' => count($convs), 'files' => count($files)]), 'conversations' => $convs,
            'files' => array_map(static fn ($f) => ['id' => (int) $f['id'], 'name' => $f['name'], 'mime' => $f['mime'], 'size' => (int) $f['size'], 'chars' => (int) $f['chars'],
                'chunks' => (int) $f['chunks'], 'ocr' => (int) $f['ocr_used'] === 1, 'created_at' => $f['created_at']], $files)];
    }

    public function save(): array
    {
        $u = $this->user();
        $ws = $this->workspace();
        $p = $this->project(false);
        $name = trim($this->str('name', 120));
        if ($name === '') {
            throw new ApiException('Nama proyek wajib diisi.', 422, ['field' => 'name']);
        }
        $color = $this->str('color', 16) ?: ($p['color'] ?? 'indigo');
        if (! in_array($color, self::COLORS, true)) {
            $color = 'indigo';
        }
        $data = ['name' => $name, 'description' => trim($this->str('description', 255)) ?: null, 'instructions' => trim($this->str('instructions', 6000)) ?: null,
            'color' => $color, 'updated_at' => Util::now()];
        if ($p) {
            $this->db->table('projects')->where('id', $p['id'])->update($data);
            $uuid = $p['uuid'];
        } else {
            if ($this->str('uuid', 36) !== '') {
                throw new ApiException('Proyek tidak ditemukan.', 404);
            }
            $used = $this->db->table('projects')->where('user_id', $u['id'])->countAllResults();
            Entitlements::assert((int) $ws['id'], 'projects', $used, 1, 'Proyek');
            $uuid = Util::uuid4();
            $this->db->table('projects')->insert($data + ['uuid' => $uuid, 'user_id' => $u['id'], 'workspace_id' => $ws['id'], 'created_at' => Util::now()]);
        }
        $row = $this->db->table('projects')->where('uuid', $uuid)->get()->getRowArray();

        return ['ok' => true, 'project' => $this->view($row)];
    }

    public function delete(): array
    {
        $u = $this->user();
        $p = $this->project();
        $withChats = (bool) $this->bool('delete_conversations');
        Knowledge::deleteProject((int) $u['id'], (int) $p['id']);
        if ($withChats) {
            $ids = array_column($this->db->table('conversations')->select('id')->where(['project_id' => $p['id'], 'user_id' => $u['id']])->get()->getResultArray(), 'id');
            foreach ($ids as $cid) {
                \App\Libraries\ContentAudit::archive((int) $cid, 'delete');
                ChatApi::deleteConversationFiles((int) $cid);
            }
            if ($ids) {
                $this->db->table('conversations')->whereIn('id', $ids)->delete();
            }
        }
        $this->db->table('projects')->where('id', $p['id'])->delete(); // percakapan tersisa: project_id → NULL

        return ['ok' => true];
    }

    public function fileUpload(): array
    {
        $u = $this->user();
        RateLimiter::hit('upload', (string) $u['id']);
        $this->input += array_map('strval', array_filter((array) $this->request->getPost(), 'is_scalar'));
        $p = $this->project();
        $files = $this->request->getFileMultiple('files') ?: array_filter([$this->request->getFile('files')]);
        if (count($files) !== 1) {
            throw new ApiException('Kirim tepat satu file.', 422);
        }

        return ['file' => Knowledge::store($u, (int) $this->workspace()['id'], $p, $files[0])];
    }

    public function fileDelete(): array
    {
        $u = $this->user();
        $p = $this->project();
        $id = (int) $this->int('file_id', 0);
        if (! $this->db->table('project_files')->where(['id' => $id, 'project_id' => $p['id']])->countAllResults() || ! Knowledge::deleteFile((int) $u['id'], $id)) {
            throw new ApiException('File tidak ditemukan.', 404);
        }

        return ['ok' => true];
    }

    /** Uji pencarian basis pengetahuan (pratinjau kutipan yang akan dipakai AI). */
    public function search(): array
    {
        $p = $this->project();
        $q = trim($this->str('q', 500));
        if ($q === '') {
            throw new ApiException('Tulis kata kunci.', 422, ['field' => 'q']);
        }

        return ['results' => array_map(static fn ($r) => ['file' => $r['file'], 'part' => $r['idx'] + 1, 'score' => $r['score'], 'excerpt' => mb_substr($r['content'], 0, 400)],
            Knowledge::search((int) $p['id'], $q, 6))];
    }

    /** Pindahkan percakapan ke proyek (uuid kosong = keluarkan dari proyek). */
    public function move(): array
    {
        $u = $this->user();
        $conv = strtolower($this->str('conversation', 36));
        $c = Util::isUuid($conv) ? $this->db->table('conversations')->where(['uuid' => $conv, 'user_id' => $u['id']])->get()->getRowArray() : null;
        if (! $c) {
            throw new ApiException('Percakapan tidak ditemukan.', 404);
        }
        $p = $this->str('uuid', 36) !== '' ? $this->project() : null;
        $this->db->table('conversations')->where('id', $c['id'])->update(['project_id' => $p['id'] ?? null]);

        return ['ok' => true, 'project' => $p ? ['uuid' => $p['uuid'], 'name' => $p['name'], 'color' => $p['color']] : null];
    }
}
