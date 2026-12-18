<?php

namespace App\Controllers;

use App\Libraries\Markdown;
use App\Libraries\Util;
use CodeIgniter\HTTP\ResponseInterface;

/** Snapshot percakapan hanya-baca yang dibagikan lewat tautan bertoken & kedaluwarsa. */
class Share extends BaseController
{
    public function view(string $token = ''): ResponseInterface
    {
        $this->response->setHeader('Cache-Control', 'no-store')->setHeader('X-Robots-Tag', 'noindex, nofollow');
        $row = preg_match('/^[a-f0-9]{48}$/', $token)
            ? db_connect()->table('conversation_shares')->where('token_hash', Util::hash($token))->where('revoked_at', null)->where('expires_at >', Util::now())->get()->getRowArray()
            : null;
        if (! $row) {
            return $this->response->setStatusCode(404)->setBody(view('share', ['snapshot' => null]));
        }
        $snapshot = json_decode($row['snapshot_json'], true);
        foreach ($snapshot['messages'] as &$m) {
            $m['html'] = Markdown::toHtml((string) $m['content']);
        }

        return $this->response->setBody(view('share', ['snapshot' => $snapshot, 'expires' => $row['expires_at'], 'appName' => config(\Config\ChatAI::class)->appName]));
    }
}
