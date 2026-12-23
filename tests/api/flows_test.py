#!/usr/bin/env python3
"""
Tes alur lengkap (melengkapi smoke_test.py): keamanan akun (ganti/reset sandi, verifikasi email, 2FA, sesi perangkat,
ekspor & hapus akun), workspace & undangan, percakapan (judul, berbagi, umpan balik, streaming), tagihan, tiket, dan
aksi admin (pengguna, paket, skill, operasional, pembaruan, kunci API, kredit).

Email ditangkap oleh server SMTP tiruan di dalam tes ini, jadi jalur kirim email sungguhan ikut teruji. Pengaturan
email dikembalikan seperti semula di akhir tes.

Jalankan:  SMOKE_ADMIN_PASSWORD=... python3 tests/api/flows_test.py   (server + provider tiruan harus berjalan)
"""
import base64
import hashlib
import hmac
import json
import os
import re
import socket
import struct
import sys
import threading
import time
import urllib.request

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import smoke_test as S  # noqa: E402

Client, check, RUN, BASE = S.Client, S.check, S.RUN, S.BASE
SMTP_PORT = int(os.environ.get('FLOWS_SMTP_PORT', '2526'))
MAILS = []


# ---------------------------------------------------------------------------- SMTP tiruan
def smtp_server():
    srv = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    srv.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    srv.bind(('127.0.0.1', SMTP_PORT))
    srv.listen(5)

    def handle(conn):
        f = conn.makefile('rb')
        send = lambda s: conn.sendall((s + '\r\n').encode())  # noqa: E731
        send('220 smtp-tiruan')
        rcpt, data = [], None
        while True:
            line = f.readline()
            if not line:
                break
            cmd = line.decode('utf-8', 'replace').strip()
            up = cmd.upper()
            if up.startswith(('EHLO', 'HELO')):
                conn.sendall(b'250-smtp-tiruan\r\n250 8BITMIME\r\n')
            elif up.startswith('RCPT TO'):
                rcpt.append(cmd.split(':', 1)[1].strip(' <>'))
                send('250 OK')
            elif up == 'DATA':
                send('354 Akhiri dengan .')
                buf = []
                while True:
                    l2 = f.readline()
                    if l2 in (b'.\r\n', b'.\n', b''):
                        break
                    buf.append(l2)
                data = b''.join(buf).decode('utf-8', 'replace')
                MAILS.append({'to': rcpt[:], 'raw': data})
                rcpt = []
                send('250 OK diterima')
            elif up == 'QUIT':
                send('221 Bye')
                break
            else:
                send('250 OK')
        conn.close()

    def loop():
        while True:
            c, _ = srv.accept()
            threading.Thread(target=handle, args=(c,), daemon=True).start()
    threading.Thread(target=loop, daemon=True).start()


def mail_body(m):
    raw = m['raw']
    if 'quoted-printable' in raw.lower():
        import quopri
        raw = quopri.decodestring(raw.encode()).decode('utf-8', 'replace')
    for part in re.findall(r'\r?\n\r?\n([A-Za-z0-9+/=\r\n]{40,})', raw):
        try:
            raw += '\n' + base64.b64decode(part).decode('utf-8', 'replace')
        except Exception:
            pass
    return raw


def wait_mail(to, kind, timeout=15):
    end = time.time() + timeout
    while time.time() < end:
        for m in MAILS:
            body = mail_body(m)
            hit = re.search(r'#' + kind + r'=([a-f0-9]{64})', body)
            if any(to in r for r in m['to']) and hit:
                MAILS.remove(m)
                return hit.group(1)
        time.sleep(0.3)
    return None


# ---------------------------------------------------------------------------- TOTP (RFC 6238)
def totp(secret, offset=0):
    key = base64.b32decode(secret.upper() + '=' * (-len(secret) % 8))
    step = int(time.time() // 30) + offset
    h = hmac.new(key, struct.pack('>Q', step), hashlib.sha1).digest()
    o = h[-1] & 15
    return '%06d' % ((struct.unpack('>I', h[o:o + 4])[0] & 0x7fffffff) % 1000000)


def anon():
    c = Client()
    c.call('session', get=True)
    return c


def new_user(tag):
    c = Client()
    c.call('session', get=True)
    email = f'flow-{tag}-{RUN}@contoh.test'
    pw = 'Alur-Uji-2026!' + RUN
    code, j = c.call('register', {'email': email, 'password': pw})
    if j.get('verification_required'):
        # 1.25: daftar manual wajib verifikasi email (SMTP tiruan aktif) sebelum bisa masuk.
        token = wait_mail(email, 'verify')
        anon().call('email_verify', {'token': token or ''})
    code2, _ = c.login(email, pw)
    return c, email, pw, code in (200, 201) and code2 == 200


def main():
    if not S.ADMIN_PASSWORD:
        print('Isi SMOKE_ADMIN_PASSWORD.')
        return 2
    smtp_server()
    A = Client()
    code, _ = A.login(S.ADMIN_EMAIL, S.ADMIN_PASSWORD)
    check(code == 200, 'login admin', code)
    code, cfg = A.call('admin_settings')
    old_mail = {x['key']: x.get('value') for x in cfg.get('settings', []) if x['key'].startswith('mail.')}

    try:
        run(A)
    finally:
        restore = {k: v for k, v in old_mail.items() if k != 'mail.pass'}
        A.call('admin_settings_save', {'values': restore})

    print(f'\n{S.passed} lulus, {len(S.failed)} gagal')
    for f in S.failed:
        print('  -', f)
    return 1 if S.failed else 0


def run(A):
    # ------------------------------------------------------------------ email
    code, j = Client().call('mail_status', get=True)
    check(code == 200 and 'status' in j, 'status email publik', j)
    code, j = A.call('admin_settings_save', {'values': {'mail.host': '127.0.0.1', 'mail.port': SMTP_PORT, 'mail.crypto': '',
                                                         'mail.user': '', 'mail.from_email': 'noreply@contoh.test', 'mail.from_name': 'Uji Alur'}})
    check(code == 200, 'atur SMTP tiruan', j)
    code, j = A.call('admin_test_email', {'to': 'penerima-' + RUN + '@contoh.test'})
    time.sleep(1)
    check(code == 200 and any(('penerima-' + RUN) in r for m in MAILS for r in m['to']), 'admin: kirim email uji lewat SMTP', j)

    # ------------------------------------------------------------------ verifikasi email & reset sandi
    # 1.25: daftar manual → email verifikasi, akun belum bisa masuk sampai tautan dibuka.
    U = anon()
    email = f'flow-akun-{RUN}@contoh.test'
    pw = 'Alur-Uji-2026!' + RUN
    MAILS.clear()
    code, j = U.call('register', {'email': email, 'password': pw})
    check(code == 200 and j.get('verification_required'), 'daftar manual → wajib verifikasi email', j)
    code, j = U.call('session', get=True)
    check(not j.get('user'), 'belum masuk sebelum verifikasi', j.get('user'))
    token1 = wait_mail(email, 'verify')
    code, j = U.call('login', {'email': email, 'password': pw})
    check(code == 403 and j.get('code') == 'email_unverified', 'masuk ditolak sebelum verifikasi', (code, j))
    code, j = anon().call('email_verify_resend', {'email': email})
    code2, j2 = anon().call('email_verify_resend', {'email': 'tidak-ada-' + email})
    token = wait_mail(email, 'verify')
    check(code == 200 and token and j.get('message') == j2.get('message'), 'kirim ulang tautan (jawaban sama untuk email tak dikenal)', j)
    code, j = anon().call('email_verify', {'token': token1 or ''})
    check(code in (404, 410, 422), 'tautan lama batal setelah kirim ulang', (code, j))
    check(bool(token1), 'kirim tautan verifikasi email', email)
    code, j = anon().call('email_verify', {'token': token or ''})
    check(code == 200, 'verifikasi email dengan token', j)
    code, j = anon().call('email_verify', {'token': token or ''})
    check(code in (404, 410, 422), 'token verifikasi tidak bisa dipakai ulang', (code, j))
    code, _ = U.login(email, pw)
    check(code == 200, 'daftar & masuk pengguna uji', email)
    code, j = U.call('session', get=True)
    check((j.get('user') or {}).get('email_verified') in (True, 1) or (j.get('user') or {}).get('email_verified_at'), 'status email terverifikasi', j.get('user'))

    P = Client()
    P.call('session', get=True)
    code, j = P.call('password_reset_request', {'email': email})
    token = wait_mail(email, 'reset')
    check(code == 200 and token, 'minta reset kata sandi → email terkirim', j)
    code, j = P.call('password_reset_request', {'email': 'tidak-ada-' + RUN + '@contoh.test'})
    check(code == 200, 'reset untuk email tak terdaftar tidak membocorkan info', (code, j))
    code, j = P.call('password_reset', {'token': token or '', 'new_password': 'pendek'})
    check(code == 422, 'kata sandi baru lemah ditolak', j)
    pw2 = 'Reset-Baru-2026!' + RUN
    code, j = P.call('password_reset', {'token': token or '', 'new_password': pw2})
    check(code == 200, 'reset kata sandi dengan token', j)
    code, j = P.call('password_reset', {'token': token or '', 'new_password': pw2 + 'x'})
    check(code in (404, 410, 422), 'token reset sekali pakai', (code, j))
    code, _ = Client().login(email, pw)
    check(code == 401, 'kata sandi lama tidak berlaku lagi', code)
    code, _ = U.call('session', get=True)
    U = Client()
    code, _ = U.login(email, pw2)
    check(code == 200, 'masuk dengan kata sandi hasil reset', code)

    # ------------------------------------------------------------------ ganti sandi
    code, j = U.call('password_change', {'current_password': 'salah' + RUN, 'new_password': 'Ganti-Lagi-2026!' + RUN})
    check(code in (401, 403, 422), 'ganti sandi dengan sandi lama salah ditolak', (code, j))
    code, j = U.call('password_change', {'current_password': pw2, 'new_password': pw2})
    check(code == 422, 'sandi baru harus berbeda', j)
    pw3 = 'Ganti-Lagi-2026!' + RUN
    code, j = U.call('password_change', {'current_password': pw2, 'new_password': pw3})
    check(code == 200, 'ganti kata sandi', j)
    code, _ = U.call('session', get=True)
    check(code == 200, 'sesi tetap aktif setelah ganti sandi', code)

    # ------------------------------------------------------------------ 2FA
    code, j = U.call('totp_status')
    check(code == 200 and not j.get('enabled'), 'status 2FA awal nonaktif', j)
    code, j = U.call('totp_begin', {'current_password': 'salah'})
    check(code in (401, 403, 422), 'mulai 2FA butuh kata sandi benar', (code, j))
    code, j = U.call('totp_begin', {'current_password': pw3})
    secret = j.get('secret', '')
    check(code == 200 and secret and j.get('otpauth_uri', '').startswith('otpauth://'), 'mulai setup 2FA', j)
    code, body, h = U.call('totp_qr', raw=True)
    check(code == 200 and ('image' in (h.get('Content-Type') or '') or body[:4] in (b'<svg', b'\x89PNG') or b'<svg' in body[:200]), 'QR 2FA', (code, body[:30]))
    code, j = U.call('totp_enable', {'code': '000000'})
    check(code == 422, 'kode 2FA salah ditolak', j)
    code, j = U.call('totp_enable', {'code': totp(secret)})
    recovery = j.get('recovery_codes') or j.get('codes') or []
    check(code == 200 and len(recovery) >= 5, 'aktifkan 2FA + kode pemulihan', j)

    L = Client()
    code, j = L.login(email, pw3)
    check(code == 200 and j.get('two_factor_required'), 'login meminta kode 2FA', j)
    code, j = L.call('session', get=True)
    check(not j.get('user'), 'belum masuk sebelum kode 2FA', j.get('user'))
    code, j = L.call('totp_challenge', {'code': '123456' if totp(secret) != '123456' else '654321'})
    check(code in (401, 403, 422), 'kode 2FA salah saat login ditolak', (code, j))
    code, j = L.call('totp_challenge', {'code': recovery[0] if recovery else ''})
    check(code == 200, 'login dengan kode pemulihan', j)
    L2 = Client()
    L2.login(email, pw3)
    code, j = L2.call('totp_challenge', {'code': recovery[0] if recovery else ''})
    check(code in (401, 403, 422), 'kode pemulihan sekali pakai', (code, j))

    # ------------------------------------------------------------------ sesi perangkat & riwayat
    code, j = U.call('session_devices')
    devs = j.get('devices', [])
    check(code == 200 and len(devs) >= 2 and any(d.get('is_current') for d in devs), 'daftar sesi perangkat', j)
    other = next((d for d in devs if not d.get('is_current') and not d.get('revoked_at')), None)
    code, j = U.call('session_revoke', {'id': other['id'] if other else 0})
    check(code == 200, 'akhiri satu sesi lain', j)
    code, j = L.call('session', get=True)
    check(not j.get('user'), 'sesi yang diakhiri ikut keluar', j.get('user'))
    cur = next((d for d in devs if d.get('is_current')), {})
    code, j = U.call('session_revoke', {'id': cur.get('id', 0)})
    check(code == 422, 'tidak bisa mengakhiri sesi sendiri lewat revoke', j)
    code, j = U.call('login_history')
    outcomes = {r['outcome'] for r in j.get('rows', [])}
    check(code == 200 and 'success' in outcomes and 'failed' in outcomes, 'riwayat login (berhasil & gagal)', outcomes)

    code, j = U.call('totp_disable', {'current_password': pw3, 'code': '000000'})
    check(code == 403, 'matikan 2FA dengan kode salah ditolak', j)
    code, j = U.call('totp_disable', {'current_password': pw3, 'code': totp(secret)})
    if code != 200:
        code, j = U.call('totp_disable', {'current_password': pw3, 'code': totp(secret, 1)})
    check(code == 200, 'matikan 2FA', j)
    code, j = U.call('session', get=True)
    check(not j.get('user'), 'mematikan 2FA memaksa semua sesi masuk ulang', j.get('user'))
    U = Client()
    code, _ = U.login(email, pw3)
    check(code == 200, 'masuk ulang tanpa 2FA', code)
    L3 = Client()
    L3.login(email, pw3)
    code, j = U.call('session_revoke_all')
    check(code == 200, 'keluarkan semua sesi lain', j)
    code, j = L3.call('session', get=True)
    check(not j.get('user'), 'sesi lain ikut keluar', j.get('user'))
    code, j = U.call('session', get=True)
    check(bool(j.get('user')), 'sesi sendiri tetap aktif', j.get('user'))

    # ------------------------------------------------------------------ percakapan (workspace dinaikkan ke Pro agar fitur berbagi tersedia)
    code, j = U.call('workspace_list')
    home_ws = next((w['uuid'] for w in j.get('workspaces', []) if w.get('current') or w.get('is_current')), (j.get('workspaces') or [{}])[0].get('uuid'))
    code, j = A.call('admin_subscription_set', {'workspace_uuid': home_ws, 'plan_code': 'pro', 'months': 1, 'status': 'active'})
    check(code == 200, 'admin mengaktifkan langganan Pro untuk workspace pengguna', j)
    code, j = U.call('chat', {'text': 'Percakapan alur ' + RUN, 'attachment_ids': []})
    conv = j.get('uuid', '')
    check(code == 200 and conv, 'chat baru', j)
    code, j = U.call('conversation_update', {'uuid': conv, 'title': 'Judul baru ' + RUN})
    check(code == 200, 'ubah judul percakapan', j)
    code, j = U.call('messages', {'uuid': conv})
    msgs = j.get('messages', [])
    check(code == 200 and (j.get('conversation') or {}).get('title', j.get('title')) == 'Judul baru ' + RUN, 'judul tersimpan', j.get('conversation'))
    ai = next((m for m in msgs if m.get('role') == 'assistant'), {})
    code, j = U.call('message_feedback', {'uuid': conv, 'message_id': ai.get('id', 0), 'value': 1})
    check(code == 200, 'umpan balik jempol pada jawaban AI', j)
    code, j = U.call('message_feedback', {'uuid': conv, 'message_id': ai.get('id', 0), 'value': 5})
    check(code == 422, 'nilai umpan balik tidak valid ditolak', j)

    code, j = U.call('conversation_share_create', {'uuid': conv, 'ttl_seconds': 3600})
    link = (j.get('share') or {}).get('url', '')
    link = BASE + link.split('/', 3)[3] if link.startswith('http') else link
    check(code == 200 and '/s/' in link, 'buat tautan berbagi', j)
    code, body, _ = Client()._open(urllib.request.Request(link if link.startswith('http') else BASE + link.lstrip('/')))
    check(code == 200 and ('Percakapan alur ' + RUN) in body.decode('utf-8', 'replace'), 'tautan berbagi bisa dibuka publik', code)
    code, j = U.call('conversation_share_revoke', {'uuid': conv})
    check(code == 200 and j.get('revoked', 0) >= 1, 'cabut tautan berbagi', j)
    code, _, _ = Client()._open(urllib.request.Request(link if link.startswith('http') else BASE + link.lstrip('/')))
    check(code in (404, 410), 'tautan yang dicabut tidak bisa dibuka', code)

    # streaming SSE
    req = urllib.request.Request(BASE + '?action=chat_stream', data=json.dumps({'text': 'Halo stream ' + RUN, 'attachment_ids': [], 'uuid': conv}).encode(),
                                 method='POST', headers={'Content-Type': 'application/json', 'X-CSRF-Token': U.csrf})
    code, body, h = U._open(req)
    text = body.decode('utf-8', 'replace')
    check(code == 200 and 'text/event-stream' in (h.get('Content-Type') or '') and 'event: delta' in text and 'event: done' in text, 'chat streaming (SSE)', text[:300])

    code, j = U.call('chat', {'text': 'Buat dokumen alur ' + RUN, 'attachment_ids': [], 'uuid': conv, 'document_format': 'pdf'})
    mid = (j.get('document') or {}).get('message_id') or j.get('message_id') or j.get('assistant_id')
    if not mid:
        _, g = U.call('messages', {'uuid': conv})
        mid = (g.get('documents') or [{}])[-1].get('message_id', 0)
    code, body, h = U.call('document_download', {'uuid': conv, 'message_id': mid}, raw=True)
    check(code == 200 and body[:5] == b'%PDF-', 'unduh dokumen dari chat', (code, body[:30]))
    X, _, _, _ = new_user('lain')
    code, body, _ = X.call('document_download', {'uuid': conv, 'message_id': mid}, raw=True)
    check(code in (403, 404), 'akun lain tidak bisa unduh dokumen dari chat orang lain', code)

    # ------------------------------------------------------------------ workspace
    code, j = U.call('workspace_list')
    check(code == 200 and len(j.get('workspaces', [])) >= 1, 'daftar workspace', j)
    code, j = U.call('workspace_create', {'name': 'Tim Alur ' + RUN})
    ws = (j.get('workspace') or {}).get('uuid') or j.get('uuid')
    check(code == 200 and ws, 'buat workspace', j)
    code, j = U.call('workspace_switch', {'workspace_uuid': ws})
    check(code == 200, 'pindah workspace', j)
    code, j = U.call('workspace_invite_create', {'email': 'flow-lain-' + RUN + '@contoh.test', 'role': 'member', 'ttl_seconds': 86400})
    inv_link = j.get('url') or j.get('link') or ''
    inv_token = (j.get('invite') or {}).get('token') or j.get('token')
    check(code == 200 and inv_token and (j.get('invite') or {}).get('emailed'), 'buat undangan workspace (+ email undangan)', j)
    code, j = X.call('workspace_invite_accept', {'token': inv_token})
    check(code == 200, 'terima undangan', j)
    code, j = X.call('workspace_invite_accept', {'token': inv_token})
    check(code in (404, 409, 410, 422), 'undangan sekali pakai', (code, j))
    code, j = U.call('workspace_members')
    member = next((m for m in j.get('members', []) if 'flow-lain' in m.get('email', '')), {})
    check(code == 200 and member, 'anggota baru tampil', j)
    code, j = U.call('workspace_member_update', {'user_id': member.get('id', 0), 'role': 'admin'})
    check(code == 200, 'ubah peran anggota', j)
    code, j = X.call('workspace_member_update', {'user_id': member.get('id', 0), 'role': 'owner'})
    check(code in (403, 422), 'anggota tidak bisa menaikkan diri jadi owner', (code, j))
    code, j = U.call('workspace_member_update', {'user_id': member.get('id', 0), 'remove': True})
    check(code == 200, 'keluarkan anggota', j)
    code, j = U.call('billing_workspace_status')
    check(code == 200, 'status tagihan workspace', j)
    code, j = U.call('workspace_billing_profile', {'company': 'PT Uji', 'npwp': '', 'address': 'Jl. Uji'})
    check(code in (200, 422), 'profil penagihan workspace', (code, j))

    # ------------------------------------------------------------------ tagihan langganan
    # Seeder membuat paket Pro berharga 0 (admin wajib mengisi harga); di database baru beri harga dulu agar bisa dibeli.
    code, j = A.call('billing_status')
    pro = next((p for p in j.get('plans', []) if p.get('code') == 'pro'), {})
    if int(pro.get('price_minor') or 0) <= 0:
        code, j = A.call('admin_plan_save', {'code': 'pro', 'price_minor': 99000})
        check(code == 200, 'admin mengisi harga paket Pro', j)
    code, j = U.call('billing_checkout', {'plan_code': 'pro', 'months': 1})
    inv = j.get('invoice') or {}
    number = inv.get('invoice_number') or j.get('invoice_number')
    check(code == 200 and number, 'checkout langganan Pro', j)
    code, j = U.call('billing_invoice', {'invoice_number': number})
    check(code == 200 and (j.get('invoice') or {}).get('invoice_number') == number, 'detail invoice', j)
    code, j = U.call('billing_invoice_status', {'order_id': number})
    check(code == 200, 'cek status invoice', j)
    code, j = U.call('billing_qris', {'invoice_number': number})
    check(code in (200, 404, 409, 422, 502) and (code == 200 or j.get('error')), 'QRIS invoice (atau pesan jelas bila DANA tak terjangkau)', (code, j))
    code, j = X.call('billing_invoice', {'invoice_number': number})
    check(code in (403, 404), 'akun lain tidak bisa melihat invoice ini', code)
    code, j = U.call('billing_invoice_cancel', {'invoice_number': number})
    check(code == 200, 'batalkan invoice', j)
    code, j = U.call('credit_topup', {'amount': 10})
    check(code in (403, 409, 422) and j.get('error'), 'top up tidak sah ditolak dengan pesan jelas', (code, j))

    # ------------------------------------------------------------------ tiket bantuan
    code, j = U.call('support_create', {'subject': 'Tiket alur ' + RUN, 'body': 'Mohon bantuan untuk tes alur otomatis.', 'category': 'technical'})
    tid = (j.get('ticket') or {}).get('number')
    check(code == 200 and tid, 'buat tiket bantuan', j)
    code, j = U.call('support_list')
    check(code == 200 and any(t.get('number') == tid for t in j.get('tickets', [])), 'daftar tiket pengguna', j)
    code, j = A.call('admin_support_get', {'number': tid})
    check(code == 200, 'admin membuka tiket', j)
    code, j = A.call('admin_support_status', {'number': tid, 'status': 'closed'})
    check(code == 200, 'admin menutup tiket', j)

    # ------------------------------------------------------------------ admin: pengguna
    code, j = A.call('admin_list')
    urow = next((x for x in j.get('users', []) if x.get('email') == email), {})
    uid = urow.get('id', 0)
    code, j = A.call('user_update', {'id': uid, 'active': 0, 'role': 'user'})
    check(code == 200, 'admin menonaktifkan pengguna', j)
    code, j = Client().login(email, pw3)
    check(code == 403, 'pengguna nonaktif tidak bisa masuk', (code, j))
    A.call('user_update', {'id': uid, 'active': 1, 'role': 'user'})
    code, j = A.call('token_limit_set', {'user_id': uid, 'monthly_token_limit': 50000})
    check(code == 200, 'admin set batas token bulanan', j)
    pw4 = 'Admin-Reset-2026!' + RUN
    code, j = A.call('admin_password_reset', {'id': uid, 'new_password': pw4})
    check(code == 200, 'admin reset kata sandi pengguna', j)
    U = Client()
    code, _ = U.login(email, pw4)
    check(code == 200, 'masuk dengan sandi dari admin', code)
    code, j = A.call('admin_subscription_set', {'workspace_uuid': ws, 'plan_code': 'pro', 'months': 1, 'status': 'active'})
    check(code == 200, 'admin mengaktifkan langganan workspace', j)
    code, j = A.call('admin_plan_save', {'code': 'pro', 'name': 'Pro', 'price_minor': -5})
    check(code == 422, 'harga paket negatif ditolak', j)
    code, j = A.call('token_report', {'month': time.strftime('%Y-%m')})
    check(code == 200, 'laporan token bulanan', str(j)[:200])

    # ------------------------------------------------------------------ admin: operasional
    for act, data in [('admin_health', {}), ('admin_readiness', {}), ('admin_metrics', {'minutes': 60}), ('billing_status', {}),
                      ('admin_backup_migration_status', {}), ('admin_token_inflight', {'mode': 'list'}), ('admin_moderation_events', {}),
                      ('admin_skill_list', {}), ('admin_api_keys', {}), ('admin_api_logs', {'page': 1}), ('admin_update_status', {}),
                      ('admin_caudit_status', {}), ('admin_alert_test', {}), ('admin_dana_test', {}), ('admin_backup_remote_test', {})]:
        code, j = A.call(act, data)
        # 502 hanya wajar untuk uji koneksi ke layanan luar (DANA/backup jarak jauh) di lingkungan tanpa internet
        ok = code in (200, 409, 422) or (code == 502 and act in ('admin_dana_test', 'admin_backup_remote_test'))
        check(ok and isinstance(j, dict) and (code == 200 or j.get('error')), 'admin: ' + act, (code, str(j)[:200]))
    code, j = A.call('admin_backup_create')
    bid = (j.get('backup') or {}).get('id') or j.get('id')
    check(code == 200, 'admin: buat backup', str(j)[:200])
    code, j = A.call('admin_verify', {'provider': False})
    check(code == 200 and j.get('checks'), 'admin: verifikasi deployment dari panel', str(j)[:200])
    code, j = A.call('admin_update_apply', {'current_password': 'salah-sekali'})
    check(code in (401, 403, 422), 'pasang pembaruan butuh kata sandi benar', (code, j))
    code, j = A.call('admin_update_rollback', {'current_password': 'salah-sekali', 'snapshot': 'x'})
    check(code in (401, 403, 422), 'rollback butuh kata sandi benar', (code, j))
    code, j = U.call('admin_health')
    check(code == 403, 'aksi admin ditolak untuk member', code)

    code, j = A.call('admin_skill_list')
    sk = (j.get('skills') or [{}])[0]
    code, j = A.call('admin_skill_save', {**{k: sk.get(k) for k in ('id', 'code', 'name', 'icon', 'description', 'system_prompt', 'default_format', 'placeholder', 'keywords', 'active')}})
    check(code == 200, 'admin menyimpan skill tanpa perubahan', (code, str(j)[:200]))

    code, j = A.call('admin_token_pack_save', {'id': 0, 'code': 'alur-' + RUN, 'name': 'Paket Alur', 'tokens': 1000, 'price_minor': 1000, 'valid_days': 30, 'active': 1})
    pid = (j.get('pack') or {}).get('id', 0)
    check(code == 200 and pid, 'admin membuat paket token', str(j)[:200])
    code, j = A.call('admin_token_pack_delete', {'id': pid})
    check(code == 200, 'admin menghapus paket token', j)
    code, j = A.call('admin_token_adjust', {'workspace_uuid': ws, 'tokens': 5000, 'valid_days': 30, 'note': 'tes alur'})
    check(code == 200, 'admin menambah token workspace', j)
    code, j = A.call('admin_credit_adjust', {'workspace_uuid': ws, 'amount': 1000, 'kind': 'adjust', 'note': 'tes alur'})
    check(code == 200, 'admin menyesuaikan saldo kredit', j)
    code, j = U.call('api_key_list')
    check(code == 200 and 'keys' in j, 'daftar API key pengguna', j)

    # ------------------------------------------------------------------ admin: bukti bayar ditolak, provider, harga, kunci API, audit
    code, st = U.call('store_overview')
    pack = (st.get('packs') or [{}])[0]
    code, j = U.call('store_buy_tokens', {'pack_code': pack.get('code', '')})
    pinv = j.get('invoice') or {}
    code, j = U.upload('billing_proof_upload', {'invoice_number': pinv.get('invoice_number', ''), 'method': 'transfer', 'note': 'alur'}, 'proof', 'bukti.png', S.png(), 'image/png')
    check(code == 200, 'unggah bukti bayar', j)
    code, j = A.call('admin_payment_list', {'filter': 'review'})
    prow = next((r for r in j.get('invoices', []) if r['invoice_number'] == pinv.get('invoice_number')), {})
    code, body, h = A.call('admin_payment_proof', {'id': prow.get('id', 0)}, raw=True)
    check(code == 200 and body[:4] in (b'\x89PNG', b'\xff\xd8\xff\xe0', b'\xff\xd8\xff\xe1', b'\xff\xd8\xff\xdb'), 'admin melihat gambar bukti bayar', (code, body[:20]))
    code, j = A.call('admin_payment_reject', {'id': prow.get('id', 0), 'reason': 'x'})
    check(code == 422, 'tolak bukti tanpa alasan cukup ditolak', j)
    code, j = A.call('admin_payment_reject', {'id': prow.get('id', 0), 'reason': 'Nominal transfer tidak sesuai (tes alur)'})
    check(code == 200, 'admin menolak bukti bayar', j)
    code, j = A.call('admin_payment_reject', {'id': prow.get('id', 0), 'reason': 'Nominal transfer tidak sesuai (tes alur)'})
    check(code == 409, 'tolak ganda ditolak', j)
    code, j = A.upload('admin_qris_decode', {}, 'image', 'qr.png', S.png(), 'image/png')
    check(code in (200, 422) and (code == 200 or j.get('error')), 'decode QRIS dari gambar (gambar tanpa QR dijawab jelas)', (code, j))

    code, j = A.call('provider_save', {'id': 0, 'name': 'Hapus ' + RUN, 'url': S.MOCK_URL, 'key': 'mock-key', 'active': 0})
    code, j = A.call('admin_list')
    prov = next((p for p in j.get('providers', []) if p.get('name') == 'Hapus ' + RUN), {})
    code, j = A.call('provider_delete', {'id': prov.get('id', 0)})
    check(code == 200, 'hapus provider', j)
    code, j = A.call('provider_delete', {'id': prov.get('id', 0)})
    check(code == 404, 'provider yang sudah dihapus 404', j)
    code, j = A.call('models_reprice', {'percent': 5000})
    check(code == 422, 'markup harga di luar batas ditolak', j)
    code, j = A.call('models_reprice', {})
    check(code == 200, 'hitung ulang harga model', str(j)[:200])

    code, j = U.call('api_key_create', {'name': 'cabut-' + RUN})
    kid = (j.get('item') or {}).get('id')
    code, j = A.call('admin_api_key_revoke', {'id': kid or ''})
    check(code == 200, 'admin mencabut API key', j)
    code, j = A.call('admin_caudit_start', {'password': S.ADMIN_PASSWORD, 'reason': 'tes alur otomatis ' + RUN})
    code, j = A.call('admin_caudit_users', {'q': 'flow-', 'page': 1})
    check(code == 200 and any('flow-akun-' + RUN in (r.get('email') or '') for r in j.get('items', [])), 'audit konten: daftar pengguna', str(j)[:200])
    code, j = A.call('admin_caudit_rescan', {'days': 1})
    check(code == 200, 'audit konten: pindai ulang', j)
    A.call('admin_caudit_end')
    code, j = A.call('admin_update_check')
    check(code in (200, 422, 502, 503) and (code == 200 or j.get('error')), 'cek pembaruan (pesan jelas bila repo/token belum diatur)', (code, j))
    code, j = A.call('admin_restore_test', {'backup_id': bid or 0})
    check(code in (200, 409, 422) and (code == 200 or j.get('error')), 'uji restore backup (atau pesan jelas bila DB uji belum ada)', (code, str(j)[:200]))

    # ------------------------------------------------------------------ ekspor & hapus akun
    code, body, h = U.call('account_export', raw=True)
    try:
        exp = json.loads(body)
    except ValueError:
        exp = {}
    check(code == 200 and (exp.get('profile') or {}).get('email') == email, 'ekspor data akun (JSON)', body[:200])
    code, j = U.call('account_delete', {'current_password': 'salah'})
    check(code in (401, 403, 422), 'hapus akun butuh kata sandi benar', (code, j))
    code, j = U.call('account_delete', {'current_password': pw4})
    check(code in (200, 409), 'hapus akun (atau ditolak bila masih owner tim berisi anggota)', (code, j))
    if code == 200:
        code, _ = Client().login(email, pw4)
        check(code in (401, 429), 'akun terhapus tidak bisa masuk', code)  # 429: batas login per email (10/menit) ikut menolak
    code, j = X.call('logout')
    check(code == 200, 'keluar', j)
    code, j = X.call('session', get=True)
    check(not j.get('user'), 'sesi berakhir setelah keluar', j.get('user'))


if __name__ == '__main__':
    sys.exit(main())
