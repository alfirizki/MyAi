#!/usr/bin/env python3
"""
Tes end-to-end lewat HTTP terhadap server yang sedang berjalan (php spark serve) + provider tiruan
(tools/mock-provider.php). Hanya memakai pustaka standar Python.

Variabel lingkungan:
  BASE_URL            (bawaan http://127.0.0.1:8080/)
  SMOKE_ADMIN_EMAIL   email admin sistem
  SMOKE_ADMIN_PASSWORD
  MOCK_PROVIDER_URL   (bawaan http://127.0.0.1:9090/v1)

Jalankan:  python3 tests/api/smoke_test.py
Membuat data uji baru (pengguna, voucher, invoice) dengan nama acak; aman dijalankan berulang.
"""
import http.cookiejar
import json
import os
import random
import string
import struct
import sys
import urllib.error
import urllib.parse
import urllib.request
import zlib

BASE = os.environ.get('BASE_URL', 'http://127.0.0.1:8080/').rstrip('/') + '/'
ADMIN_EMAIL = os.environ.get('SMOKE_ADMIN_EMAIL', 'admin@chatai.local')
ADMIN_PASSWORD = os.environ.get('SMOKE_ADMIN_PASSWORD', '')
MOCK_URL = os.environ.get('MOCK_PROVIDER_URL', 'http://127.0.0.1:9090/v1')

RUN = ''.join(random.choices(string.ascii_lowercase + string.digits, k=6))
passed, failed = 0, []


def check(cond, label, detail=''):
    global passed
    if cond:
        passed += 1
        print('ok   ', label)
    else:
        failed.append(label)
        print('FAIL ', label, str(detail)[:400])


class Client:
    def __init__(self):
        self.op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.csrf = ''

    def _open(self, req):
        try:
            r = self.op.open(req, timeout=60)
            return r.status, r.read(), r.headers
        except urllib.error.HTTPError as e:
            return e.code, e.read(), e.headers

    def call(self, action, data=None, get=False, raw=False, csrf=True):
        req = urllib.request.Request(BASE + '?action=' + action, data=None if get else json.dumps(data or {}).encode(),
                                     method='GET' if get else 'POST',
                                     headers={'Content-Type': 'application/json', **({'X-CSRF-Token': self.csrf} if csrf else {})})
        code, body, headers = self._open(req)
        if raw:
            return code, body, headers
        try:
            j = json.loads(body)
        except ValueError:
            j = {'_raw': body[:200]}
        if isinstance(j, dict) and j.get('csrf'):
            self.csrf = j['csrf']
        return code, j

    def upload(self, action, fields, file_field, filename, content, mime):
        boundary = '----smoke' + RUN
        parts = []
        for k, v in fields.items():
            parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode())
        parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{file_field}"; filename="{filename}"\r\nContent-Type: {mime}\r\n\r\n'.encode() + content + b'\r\n')
        parts.append(f'--{boundary}--\r\n'.encode())
        req = urllib.request.Request(BASE + '?action=' + action, data=b''.join(parts), method='POST',
                                     headers={'Content-Type': 'multipart/form-data; boundary=' + boundary, 'X-CSRF-Token': self.csrf})
        code, body, _ = self._open(req)
        j = json.loads(body)
        if isinstance(j, dict) and j.get('csrf'):
            self.csrf = j['csrf']
        return code, j

    def login(self, email, password):
        self.call('session', get=True)
        code, j = self.call('login', {'email': email, 'password': password})
        if code == 200 and not j.get('two_factor_required'):
            self.complete_profile()
        return code, j

    def complete_profile(self):
        """Profil wajib (1.25): akun uji baru melengkapinya seperti pengguna sungguhan sesudah mendaftar."""
        _, s = self.call('session', get=True)
        if (s.get('user') or {}).get('profile_required'):
            self.call('profile_update', {'gender': 'male', 'country': 'ID', 'province_code': '12', 'city_code': '1275'})


def png(w=48, h=48):
    """PNG RGB acak (cukup besar dan valid untuk validasi bukti bayar)."""
    raw = b''.join(b'\x00' + bytes(random.getrandbits(8) for _ in range(w * 3)) for _ in range(h))

    def chunk(t, d):
        return struct.pack('>I', len(d)) + t + d + struct.pack('>I', zlib.crc32(t + d) & 0xffffffff)
    return b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', w, h, 8, 2, 0, 0, 0)) + chunk(b'IDAT', zlib.compress(raw)) + chunk(b'IEND', b'')


def v1(key, body, path='v1/chat/completions'):
    req = urllib.request.Request(BASE + path, data=json.dumps(body).encode(), method='POST',
                                 headers={'Content-Type': 'application/json', 'Authorization': 'Bearer ' + key})
    try:
        r = urllib.request.urlopen(req, timeout=60)
        return r.status, json.loads(r.read())
    except urllib.error.HTTPError as e:
        return e.code, json.loads(e.read() or b'{}')


def main():
    if not ADMIN_PASSWORD:
        print('Isi SMOKE_ADMIN_PASSWORD (dan SMOKE_ADMIN_EMAIL).')
        return 2

    # ---------------------------------------------------------------- auth & CSRF
    A = Client()
    code, _ = A.login(ADMIN_EMAIL, 'kata-sandi-salah-sekali')
    check(code == 401, 'login salah ditolak 401', code)
    code, j = A.login(ADMIN_EMAIL, ADMIN_PASSWORD)
    check(code == 200 and j.get('ok'), 'login admin', j)
    code, j = A.call('session', get=True)
    check(code == 200 and (j.get('user') or {}).get('role') == 'admin', 'sesi admin', j)
    code, _ = A.call('admin_list', csrf=False)
    check(code == 403, 'tanpa token CSRF ditolak 403', code)

    # ---------------------------------------------------------------- pengaturan
    code, j = A.call('admin_settings_save', {'values': {
        'app.registration_open': True, 'billing.gateway': 'manual', 'billing.unique_code': True,
        'billing.bank_accounts': 'BCA | 1234567890 | PT Uji', 'billing.business_name': 'PT Uji Otomatis'}})
    check(code == 200, 'simpan pengaturan pembayaran', j)

    code, j = A.call('admin_settings_save', {'values': {'research.country': 'indonesia'}})
    check(code == 422, 'kode negara riset tidak valid ditolak', j)
    code, j = A.call('admin_settings_save', {'values': {'research.searxng_auth': 'tanpa-titik-dua'}})
    check(code == 422, 'login SearXNG harus user:sandi', j)
    code, j = A.call('admin_research_test', {'provider': 'serper', 'query': 'uji'})
    check(code == 422 and 'belum diatur' in j.get('error', ''), 'uji mesin pencari tanpa API key ditolak jelas', j)
    code, j = A.call('admin_settings', get=False)
    keys = {x['key']: x for x in j.get('settings', [])}
    check('serpapi_bing' in (keys.get('research.provider') or {}).get('options', []) and 'research.fallback' in keys, 'pilihan mesin pencari Google/Bing/cadangan', list(keys)[:5])
    code, j = A.call('admin_settings_save', {'values': {'app.name': '<b>x</b>'}})
    check(code == 422, 'nama aplikasi dengan tanda < > ditolak', j)

    # ---------------------------------------------------------------- provider tiruan & chat
    code, j = A.call('admin_list')
    mock = [m for m in j.get('models', []) if m.get('upstream') == 'mock-chat']
    if not mock:
        A.call('provider_save', {'id': 0, 'name': 'Mock CI', 'url': MOCK_URL, 'key': 'mock-key', 'active': 1})
        code, j = A.call('admin_list')
        mock = [m for m in j.get('models', []) if m.get('upstream') == 'mock-chat']
    check(bool(mock), 'provider tiruan tersinkron (model mock-chat)', j.get('models') if isinstance(j, dict) else j)
    if mock:
        code, j = A.call('model_default', {'id': mock[0]['id']})
        check(code == 200, 'set model default', j)
    code, body, _ = A._open(urllib.request.Request(BASE + 'manifest.webmanifest'))
    try:
        man = json.loads(body)
    except ValueError:
        man = {}
    check(code == 200 and man.get('name'), 'manifest dinamis memakai nama aplikasi', body[:200])
    code, body, _ = Client()._open(urllib.request.Request(BASE))
    html = body.decode('utf-8', 'replace')
    check(code == 200 and 'landing-data' in html and 'id="harga"' in html and (not mock or str(mock[0].get('label') or mock[0].get('name') or '') in html),
          'landing page memuat paket & model dari admin', code)
    code, body, _ = Client()._open(urllib.request.Request(BASE + '/docs/api'))
    guide = body.decode('utf-8', 'replace')
    check(code == 200 and '/v1' in guide and 'id="opencode"' in guide and 'id="hermes"' in guide, 'halaman panduan API publik tampil', code)
    code, j = A.call('chat', {'text': 'Halo dari tes otomatis', 'attachment_ids': []})
    check(code == 200 and j.get('uuid') and 'Halo dari tes otomatis' in (j.get('answer') or ''), 'chat admin dijawab provider', j)

    # ---------------------------------------------------------------- registrasi member
    U = Client()
    U.call('session', get=True)
    email = f'smoke-{RUN}@contoh.test'
    code, j = U.call('register', {'email': email, 'password': 'Uji-Otomatis-2026!' + RUN})
    check(code in (200, 201), 'registrasi pengguna baru', j)
    code, j = U.login(email, 'Uji-Otomatis-2026!' + RUN)
    check(code == 200, 'login pengguna baru', j)
    code, store = U.call('store_overview')
    check(code == 200 and store['workspace']['can_buy'] and len(store['packs']) >= 1, 'Toko: overview & paket token', store)
    pack = next((p for p in store.get('packs', []) if p['code'] == 'token-1m'), store.get('packs', [None])[0])

    # ---------------------------------------------------------------- voucher
    vcode = 'SMOKE' + RUN.upper()
    code, j = A.call('admin_voucher_save', {'code': vcode, 'type': 'percent', 'value': 20, 'max_discount': 50000, 'applies_to': 'all',
                                            'max_uses': 5, 'max_per_workspace': 1, 'ends_at': '2099-12-31T23:59:00Z', 'description': 'tes otomatis'})
    check(code == 200 and any(v['code'] == vcode for v in j.get('vouchers', [])), 'admin membuat voucher', j)
    code, j = A.call('admin_voucher_save', {'code': vcode, 'type': 'percent', 'value': 10})
    check(code == 409, 'kode voucher ganda ditolak 409', j)
    code, j = A.call('admin_voucher_save', {'code': 'X' + RUN, 'type': 'percent', 'value': 150})
    check(code == 422, 'diskon > 100% ditolak', j)
    ended = 'END' + RUN.upper()
    A.call('admin_voucher_save', {'code': ended, 'type': 'fixed', 'value': 5000, 'starts_at': '2020-01-01T00:00:00Z', 'ends_at': '2020-02-01T00:00:00Z'})

    code, j = U.call('store_voucher_check', {'code': 'TIDAKADA' + RUN})
    check(code == 422, 'voucher tidak dikenal 422', j)
    code, j = U.call('store_voucher_check', {'code': ended.lower()})
    check(code == 422 and 'berakhir' in j.get('error', ''), 'voucher kedaluwarsa ditolak', j)
    code, j = U.call('store_voucher_check', {'code': vcode.lower()})
    check(code == 200 and j['voucher']['code'] == vcode and j['voucher']['type'] == 'percent', 'cek voucher valid', j)

    # ---------------------------------------------------------------- beli token + voucher → bayar → konfirmasi
    code, j = U.call('store_buy_tokens', {'pack_code': pack['code'], 'voucher': vcode})
    inv = j.get('invoice', {})
    expect = pack['price_minor'] - min(50000, pack['price_minor'] * 20 // 100)
    check(code == 200 and inv.get('discount_minor') == pack['price_minor'] - expect and inv.get('voucher') == vcode, 'invoice berdiskon voucher', j)
    check(inv.get('amount_minor', 0) - inv.get('unique_code', 0) == expect, 'nominal = harga − diskon (+ kode unik)', inv)
    number = inv.get('invoice_number', '')
    code, j = U.call('store_buy_tokens', {'pack_code': pack['code'], 'voucher': vcode})
    check(code == 200 and j['invoice']['invoice_number'] == number, 'beli ulang memakai invoice terbuka yang sama', j)
    code, b, _ = U.call('billing_receipt', {'invoice_number': number}, raw=True)
    check(code == 409, 'kwitansi belum tersedia sebelum lunas', code)
    code, j = U.upload('billing_proof_upload', {'invoice_number': number, 'method': 'transfer', 'note': 'tes'}, 'proof', 'bukti.png', png(), 'image/png')
    check(code == 200, 'unggah bukti bayar', j)

    code, j = A.call('admin_payment_list', {'filter': 'review'})
    row = next((r for r in j.get('invoices', []) if r['invoice_number'] == number), None)
    check(row is not None and row.get('voucher') == vcode, 'admin melihat invoice + voucher', j)
    code, j = A.call('admin_payment_confirm', {'id': row['id'] if row else 0, 'note': 'tes otomatis'})
    check(code == 200 and j.get('tokens_balance', 0) >= pack['tokens'], 'konfirmasi → token masuk', j)
    code, j = A.call('admin_payment_confirm', {'id': row['id'] if row else 0})
    check(code == 409, 'konfirmasi ganda ditolak', j)

    code, b, h = U.call('billing_receipt', {'invoice_number': number}, raw=True)
    check(code == 200 and b[:5] == b'%PDF-' and 'pdf' in h.get('Content-Type', ''), 'kwitansi PDF pelanggan', (code, b[:40]))
    code, b, _ = A.call('admin_payment_receipt', {'invoice_number': number}, raw=True)
    check(code == 200 and b[:5] == b'%PDF-', 'kwitansi PDF dari admin', code)
    O = Client()
    O.login(ADMIN_EMAIL, ADMIN_PASSWORD)
    code, store = U.call('store_overview')
    order = next((o for o in store.get('orders', []) if o['invoice_number'] == number), {})
    check(order.get('status') == 'paid' and order.get('voucher') == vcode and store['wallet']['balance'] >= pack['tokens'], 'pesanan lunas & saldo token di Toko', order)

    # dasbor member & kuota sidebar mencerminkan kuota paket workspace + token tambahan
    code, d = U.call('member_dashboard')
    check(code == 200 and d['subscription']['plan_code'] == 'free' and d['plan_tokens']['limit'] == 100000
          and d['wallet']['balance'] >= pack['tokens'] and len(d['daily']) == 30
          and any(i['invoice_number'] == number and i['status'] == 'paid' for i in d['invoices'])
          and next(f for f in d['features'] if f['key'] == 'api_access')['enabled'] is False, 'dasbor member', d)
    code, q = U.call('token_status')
    check(code == 200 and q.get('workspace', {}).get('limit') == 100000 and q['workspace']['wallet'] >= pack['tokens'], 'kuota sidebar: paket workspace', q)

    # paket Free: tidak bisa memilih model dan tidak bisa membuat API key
    code, j = U.call('skill_list')
    check(code == 200 and j.get('model_choice') is False, 'Free: model_choice nonaktif', j)
    if mock:
        code, j = U.call('chat', {'text': 'pilih model', 'attachment_ids': [], 'model_id': mock[0]['id']})
        check(code == 403 and j.get('feature') == 'model_choice', 'Free: chat dengan model pilihan ditolak 403', j)
    code, j = U.call('chat', {'text': 'Halo dengan model default', 'attachment_ids': []})
    check(code == 200 and j.get('answer'), 'Free: chat tanpa memilih model tetap jalan', j)
    code, j = U.call('api_key_create', {'name': 'kunci free'})
    check(code == 403, 'Free: membuat API key ditolak 403', j)
    code, j = U.call('session', get=True)
    check(code == 200 and (j.get('app') or {}).get('version'), 'sesi menyertakan versi aplikasi', j.get('app'))

    # batas per workspace: voucher yang sama untuk paket lain di workspace ini ditolak
    code, j = U.call('store_buy_tokens', {'pack_code': next((p['code'] for p in store['packs'] if p['code'] != pack['code']), pack['code']), 'voucher': vcode})
    check(code == 422 and 'workspace' in j.get('error', ''), 'voucher dibatasi 1× per workspace', j)
    code, j = A.call('admin_voucher_delete', {'id': next(v['id'] for v in A.call('admin_store')[1]['vouchers'] if v['code'] == vcode)})
    check(code == 409, 'voucher yang sudah dipakai tidak bisa dihapus', j)
    code, j = A.call('admin_store')
    v = next(v for v in j['vouchers'] if v['code'] == vcode)
    check(v['paid'] == 1 and v['used'] == 1 and v['discount_total'] == pack['price_minor'] - expect, 'statistik voucher di admin', v)

    # ---------------------------------------------------------------- API /v1
    code, j = U.call('api_key_create', {'name': 'smoke ' + RUN})
    check(code == 403 and j.get('feature') == 'api_access', 'paket Free tanpa akses API ditolak', j)
    # Jalankan ulang di database yang sama: cabut kunci uji dari putaran sebelumnya agar batas 10 kunci aktif tidak penuh.
    for k in A.call('api_key_list')[1].get('keys', []):
        if k.get('status') == 'active' and str(k.get('name', '')).split(' ')[0] in ('smoke', 'audit'):
            A.call('api_key_revoke', {'id': k['id']})
    code, j = A.call('api_key_create', {'name': 'smoke ' + RUN})
    key = j.get('key', '')
    kid = (j.get('item') or {}).get('id', 0)
    check(code == 200 and key.startswith('symdig-'), 'buat API key (workspace admin)', j)
    code, j = v1(key, {'model': 'auto', 'messages': [{'role': 'user', 'content': 'halo api'}]})
    check(code == 200 and 'halo api' in json.dumps(j) and j.get('usage', {}).get('total_tokens', 0) > 0, '/v1/chat/completions dijawab + usage', j)
    # nama model kustom: pelanggan melihat nama dari admin, bukan ID provider
    mid = mock[0]['id'] if mock else 0
    alias = 'Jhon Pro ' + RUN
    code, j = A.call('model_options', {'id': mid, 'name': alias})
    check(code == 200 and j.get('name') == alias, 'admin mengganti nama model', j)
    code, j = A.call('model_options', {'id': mid, 'name': 'auto'})
    check(code == 422, 'nama model "auto" ditolak', j)
    code, j = A.call('model_options', {'id': mid, 'name': '<script>'})
    check(code == 422, 'nama model dengan karakter aneh ditolak', j)
    other = next((m for m in A.call('admin_list')[1].get('models', []) if m['id'] != mid), None)
    if other:
        code, j = A.call('model_options', {'id': other['id'], 'name': alias.upper()})
        check(code == 409, 'nama model ganda ditolak (tanpa beda huruf besar/kecil)', j)
    code, j = v1(key, {'model': alias, 'messages': [{'role': 'user', 'content': 'halo nama baru'}]})
    check(code == 200 and j.get('model') == alias, '/v1 memakai nama model kustom', j)
    code, j = v1(key, {'model': 'mock-chat', 'messages': [{'role': 'user', 'content': 'halo'}]})
    check(code == 404 or (code == 400 and 'model' in json.dumps(j)), 'ID provider asli tidak bisa dipakai di /v1', j)
    req = urllib.request.Request(BASE + 'v1/models', headers={'Authorization': 'Bearer ' + key})
    code, body, _ = Client()._open(req)
    ids = [m['id'] for m in json.loads(body).get('data', [])]
    check(alias in ids and 'mock-chat' not in ids, '/v1/models hanya menampilkan nama kustom', ids)
    code, j = A.call('chat', {'text': 'Halo nama model', 'attachment_ids': []})
    check(code == 200 and j.get('model') == alias, 'chat menampilkan nama model kustom', {k: j.get(k) for k in ('model', 'error')})
    code, j = A.call('model_options', {'id': mid, 'name': ''})
    check(code == 200 and j.get('name') == 'mock-chat', 'nama kosong = kembali ke ID provider', j)

    # function calling: model meminta tool → klien mengirim hasil tool → model menjawab
    tools = [{'type': 'function', 'function': {'name': 'cuaca', 'description': 'Cuaca kota', 'parameters': {'type': 'object', 'properties': {'kota': {'type': 'string'}}}}}]
    code, j = v1(key, {'model': 'auto', 'messages': [{'role': 'user', 'content': 'cuaca pekanbaru?'}], 'tools': tools})
    call = ((j.get('choices') or [{}])[0].get('message') or {}).get('tool_calls') or []
    check(code == 200 and call and call[0]['function']['name'] == 'cuaca' and j['choices'][0]['finish_reason'] == 'tool_calls', 'function calling: tool_calls dikembalikan', j)
    if call:
        code, j = v1(key, {'model': 'auto', 'tools': tools, 'messages': [{'role': 'user', 'content': 'cuaca pekanbaru?'},
                     {'role': 'assistant', 'content': None, 'tool_calls': call}, {'role': 'tool', 'tool_call_id': call[0]['id'], 'content': 'cerah 31C'}]})
        check(code == 200 and 'cerah 31C' in json.dumps(j), 'function calling: hasil tool dijawab model', j)
    # /v1/completions (format lama) & /v1/responses (Responses API)
    code, j = v1(key, {'model': 'auto', 'prompt': 'halo format lama', 'max_tokens': 50}, 'v1/completions')
    check(code == 200 and j.get('object') == 'text_completion' and 'halo format lama' in j['choices'][0]['text'], '/v1/completions dijawab', j)
    code, j = v1(key, {'model': 'auto', 'instructions': 'jawab singkat', 'input': 'halo responses'}, 'v1/responses')
    check(code == 200 and j.get('object') == 'response' and j.get('status') == 'completed' and 'halo responses' in j.get('output_text', '') and j.get('usage', {}).get('total_tokens', 0) > 0, '/v1/responses dijawab + usage', j)
    rtools = [{'type': 'function', 'name': 'cuaca', 'description': 'Cuaca kota', 'parameters': {'type': 'object', 'properties': {'kota': {'type': 'string'}}}}]
    code, j = v1(key, {'model': 'auto', 'input': [{'role': 'user', 'content': [{'type': 'input_text', 'text': 'cuaca pekanbaru?'}]}], 'tools': rtools}, 'v1/responses')
    fc = [o for o in j.get('output', []) if o.get('type') == 'function_call']
    check(code == 200 and fc and fc[0]['name'] == 'cuaca', '/v1/responses: function_call dikembalikan', j)
    if fc:
        code, j = v1(key, {'model': 'auto', 'tools': rtools, 'input': [{'role': 'user', 'content': 'cuaca pekanbaru?'}, fc[0], {'type': 'function_call_output', 'call_id': fc[0]['call_id'], 'output': 'hujan 24C'}]}, 'v1/responses')
        check(code == 200 and 'hujan 24C' in j.get('output_text', ''), '/v1/responses: hasil tool dijawab model', j)
    code, j = v1(key, {'model': 'auto', 'input': 'x', 'previous_response_id': 'resp_abc'}, 'v1/responses')
    check(code == 400 and j.get('error', {}).get('param') == 'previous_response_id', '/v1/responses: previous_response_id ditolak jelas', j)
    sreq = urllib.request.Request(BASE + 'v1/responses', data=json.dumps({'model': 'auto', 'input': 'halo stream', 'stream': True}).encode(), method='POST',
                                  headers={'Content-Type': 'application/json', 'Authorization': 'Bearer ' + key})
    events = urllib.request.urlopen(sreq, timeout=60).read().decode()
    check('event: response.created' in events and 'response.output_text.delta' in events and 'event: response.completed' in events, '/v1/responses stream (event response.*)', events[:300])
    # riwayat permintaan, grafik harian, pembatasan IP per kunci
    code, j = A.call('api_logs', {'status': 'error'})
    check(code == 200 and any(i['status'] == 400 and i['endpoint'] == 'responses' for i in j.get('items', [])), 'riwayat permintaan mencatat request gagal', j.get('items', [])[:2])
    code, j = A.call('api_logs', {'key': kid})
    check(code == 200 and j.get('total', 0) >= 5 and all(i['key']['id'] == kid for i in j['items']), 'riwayat permintaan per kunci', j.get('total'))
    code, j = A.call('api_usage_daily', {'days': 7})
    check(code == 200 and len(j.get('series', [])) == 7 and j['series'][-1]['requests'] >= 5, 'pemakaian harian untuk grafik', j.get('series', [])[-1:])
    code, j = A.call('api_key_update', {'id': kid, 'name': 'smoke ' + RUN, 'allowed_ips': '203.0.113.0/24'})
    check(code == 200 and j['item']['allowed_ips'] == ['203.0.113.0/24'], 'ubah API key: batasi IP', j)
    code, j = v1(key, {'model': 'auto', 'messages': [{'role': 'user', 'content': 'halo'}]})
    check(code == 403 and j.get('error', {}).get('code') == 'ip_not_allowed', 'IP di luar daftar ditolak', j)
    code, j = A.call('api_key_update', {'id': kid, 'name': 'smoke ' + RUN, 'allowed_ips': ''})
    code, j = v1(key, {'model': 'auto', 'messages': [{'role': 'user', 'content': 'halo lagi'}]})
    check(code == 200, 'IP dibuka kembali', j)
    code, j = v1(key, {'model': 'auto', 'messages': [{'role': 'user', 'content': 'x'}], 'tools': [{'type': 'function', 'function': {'name': 'nama salah!'}}]})
    check(code == 400 and 'tools[0]' in json.dumps(j), 'tool dengan nama tidak valid ditolak', j)
    # embeddings & gambar: tandai model mock-embed / mock-image dari provider tiruan
    code, j = A.call('admin_list')
    pid = next((m.get('provider_id') for m in j.get('models', []) if m.get('upstream') == 'mock-chat'), 0)
    A.call('provider_sync', {'provider_id': pid})
    code, j = A.call('admin_list')
    by_up = {m.get('upstream'): m for m in j.get('models', [])}
    for up, kind in (('mock-embed', 'embedding'), ('mock-image', 'image')):
        if up in by_up:
            A.call('model_active', {'id': by_up[up]['id'], 'active': 1})
            A.call('model_options', {'id': by_up[up]['id'], 'kind': kind, 'user_selectable': 1, 'price_input': 100, 'price_request': 500})
    code, j = v1(key, {'model': 'mock-embed', 'input': ['halo dunia', 'apa kabar']}, 'v1/embeddings')
    check(code == 200 and len(j.get('data', [])) == 2 and j['data'][0]['embedding'] and j.get('usage', {}).get('prompt_tokens', 0) > 0, '/v1/embeddings', j)
    code, j = v1(key, {'model': 'mock-embed', 'messages': [{'role': 'user', 'content': 'x'}]})
    check(code == 400 and j.get('error', {}).get('code') == 'model_wrong_type', 'model embedding ditolak di chat/completions', j)
    code, j = v1(key, {'model': 'mock-image', 'prompt': 'kucing oranye', 'n': 1}, 'v1/images/generations')
    check(code == 200 and len(j.get('data', [])) == 1 and len(j['data'][0].get('b64_json', '')) > 100 and j.get('usage', {}).get('cost_idr') == 500, '/v1/images/generations (ditagih per gambar)', {k: v for k, v in j.items() if k != 'data'})
    code, j = A.call('admin_settings_save', {'values': {'moderation.enabled': True, 'moderation.blocklist': 'kata-uji-terlarang'}})
    code, j = v1(key, {'model': 'auto', 'messages': [{'role': 'user', 'content': 'tolong bahas kata-uji-terlarang ini'}]})
    check(code == 400 and j.get('error', {}).get('code') == 'content_policy', 'moderasi menolak kata terlarang (API)', j)
    code, j = A.call('chat', {'text': 'ini KATA-UJI-TERLARANG di chat', 'attachment_ids': []})
    check(code == 400 and 'kebijakan' in j.get('error', ''), 'moderasi menolak kata terlarang (chat)', j)
    A.call('admin_settings_save', {'values': {'moderation.blocklist': ''}})
    code, j = A.call('api_key_revoke', {'id': kid})
    check(code == 200, 'cabut API key', j)
    code, j = v1(key, {'model': 'auto', 'messages': [{'role': 'user', 'content': 'halo'}]})
    check(code == 401, '/v1 kunci dicabut 401', j)
    code, j = v1('symdig-salah', {'model': 'auto', 'messages': [{'role': 'user', 'content': 'halo'}]})
    check(code == 401, '/v1 kunci salah 401', j)

    # ---------------------------------------------------------------- referral, tiket bantuan, PPN, refund
    code, j = A.call('admin_settings_save', {'values': {'referral.enabled': True, 'referral.reward_type': 'tokens', 'referral.tokens': 50000, 'referral.first_only': True,
                                                        'billing.tax_enabled': True, 'billing.tax_rate': 11, 'billing.seller_npwp': '0123456789012345'}})
    check(code == 200, 'aktifkan referral & PPN', j)
    code, ref = U.call('referral_overview')
    check(code == 200 and ref.get('enabled') and len(ref.get('code', '')) == 8 and ref['link'].endswith('?ref=' + ref['code']), 'referral: kode & tautan', ref)
    R = Client()
    R.call('session', get=True)
    remail = f'smoke-ref-{RUN}@contoh.test'
    code, j = R.call('register', {'email': remail, 'password': 'Uji-Otomatis-2026!' + RUN, 'ref': ref.get('code', '').lower()})
    R.complete_profile()  # 1.25: profil wajib sebelum membeli/chat
    check(code in (200, 201), 'registrasi lewat tautan referral', j)
    code, ref2 = U.call('referral_overview')
    check(ref2.get('signups') == 1, 'referral: pendaftar tercatat', ref2)

    code, j = R.call('support_create', {'subject': 'Token belum masuk', 'category': 'billing', 'body': 'Halo, saya sudah bayar tapi token belum masuk.'})
    tnum = (j.get('ticket') or {}).get('number', '')
    check(code == 200 and tnum.startswith('TKT-') and j['ticket']['status'] == 'open', 'tiket bantuan dibuat', j)
    code, j = R.call('support_create', {'subject': 'x', 'category': 'general', 'body': 'ok'})
    check(code == 422, 'tiket dengan judul terlalu pendek ditolak', j)
    code, j = U.call('support_get', {'number': tnum})
    check(code == 404, 'tiket orang lain tidak bisa dibuka', j)
    code, j = A.call('admin_support_list', {'status': 'open'})
    check(code == 200 and any(t['number'] == tnum and t['customer'] == remail for t in j.get('tickets', [])), 'admin melihat tiket terbuka', j)
    code, j = A.call('admin_support_reply', {'number': tnum, 'body': 'Baik, kami cek dulu ya.'})
    check(code == 200 and j['ticket']['status'] == 'answered', 'admin membalas → status Dibalas', j)
    code, j = R.call('support_get', {'number': tnum})
    msgs = (j.get('ticket') or {}).get('messages', [])
    check(code == 200 and len(msgs) == 2 and msgs[1]['staff'] and msgs[1]['author'] == 'Tim dukungan', 'pelanggan melihat balasan tim (nama staf disamarkan)', j)
    code, j = R.call('support_close', {'number': tnum})
    check(code == 200 and j['ticket']['status'] == 'closed', 'pelanggan menutup tiket', j)
    code, j = R.call('support_reply', {'number': tnum, 'body': 'Ternyata masih belum masuk.'})
    check(code == 200 and j['ticket']['status'] == 'open', 'balasan pelanggan membuka ulang tiket', j)

    code, j = R.call('workspace_billing_profile_save', {'name': 'PT Uji Coba', 'npwp': '12.345', 'address': 'Jl. Contoh 1, Pekanbaru'})
    check(code == 422, 'NPWP tidak valid ditolak', j)
    code, j = R.call('workspace_billing_profile_save', {'name': 'PT Uji Coba', 'npwp': '01.234.567.8-901.000', 'address': 'Jl. Contoh 1, Pekanbaru', 'email': 'finance@contoh.test'})
    check(code == 200 and j['profile']['npwp'] == '012345678901000', 'profil penagihan + NPWP disimpan', j)

    code, j = R.call('store_buy_tokens', {'pack_code': pack['code']})
    rinv = j.get('invoice', {})
    code, j = A.call('admin_payment_list', {'filter': 'open'})
    rrow = next((r for r in j.get('invoices', []) if r['invoice_number'] == rinv.get('invoice_number')), None)
    code, j = A.call('admin_payment_confirm', {'id': rrow['id'] if rrow else 0})
    check(code == 200, 'pembayaran teman yang diajak dikonfirmasi', j)
    code, ref3 = U.call('referral_overview')
    check(ref3.get('paid') == 1 and ref3.get('tokens_earned') == 50000, 'referral: komisi token masuk ke pengajak', ref3)
    code, j = A.call('admin_payment_list', {'filter': 'paid'})
    prow = next((r for r in j.get('invoices', []) if r['invoice_number'] == rinv.get('invoice_number')), {})
    amt = int(rinv.get('amount_minor', 0))
    check(prow.get('tax_minor') is not None and int(prow['tax_minor']) == round(amt * 11 / 111), 'PPN 11% (termasuk) dibekukan saat lunas', prow)
    code, b, _ = R.call('billing_receipt', {'invoice_number': rinv.get('invoice_number')}, raw=True)
    check(code == 200 and b[:5] == b'%PDF-', 'faktur/kwitansi PDF dengan PPN', code)

    code, j = A.call('admin_invoice_refund', {'id': prow.get('id', 0), 'amount': amt, 'note': 'x'})
    check(code == 422, 'refund tanpa alasan ditolak', j)
    code, j = A.call('admin_invoice_refund', {'id': prow.get('id', 0), 'amount': amt, 'note': 'Tes refund otomatis (' + tnum + ')', 'reverse': True})
    eff = j.get('effects', {})
    check(code == 200 and eff.get('tokens_removed', 0) > 0 and eff.get('referral_reversed') is not None, 'refund: token ditarik & komisi referral dibatalkan', j)
    code, j = A.call('admin_invoice_refund', {'id': prow.get('id', 0), 'amount': amt, 'note': 'ulang'})
    check(code == 409, 'refund ganda ditolak', j)
    code, ref4 = U.call('referral_overview')
    check(ref4.get('paid') == 0, 'referral: komisi berstatus dibatalkan', ref4)
    code, j = A.call('admin_payment_list', {'filter': 'refunded'})
    check(any(r['invoice_number'] == rinv.get('invoice_number') and r['refund_minor'] == amt for r in j.get('invoices', [])), 'invoice tampil di daftar Direfund', j)
    code, b, _ = R.call('billing_receipt', {'invoice_number': rinv.get('invoice_number')}, raw=True)
    check(code == 200 and b[:5] == b'%PDF-', 'kwitansi invoice direfund tetap bisa diunduh', code)
    code, j = U.call('admin_invoice_refund', {'id': prow.get('id', 0), 'amount': 1, 'note': 'coba'})
    check(code == 403, 'pengguna biasa tidak bisa refund', j)
    A.call('admin_settings_save', {'values': {'referral.enabled': False, 'billing.tax_enabled': False}})

    # ---------------------------------------------------------------- URL halaman masuk
    import http.client
    u = urllib.parse.urlparse(BASE)
    for path, want in (('/masuk', '/auth'), ('/daftar', '/auth/daftar')):
        conn = http.client.HTTPConnection(u.hostname, u.port or 80, timeout=30)
        conn.request('GET', path)
        r = conn.getresponse()
        loc = r.getheader('Location') or ''
        r.read(); conn.close()
        check(r.status == 301 and urllib.parse.urlparse(loc).path == want, f'{path} dialihkan permanen ke {want}', (r.status, loc))
    for path in ('auth', 'auth/daftar'):
        code, body, _ = Client()._open(urllib.request.Request(BASE + path))
        check(code == 200 and b'app.js' in body, f'/{path} membuka aplikasi (halaman masuk)', code)

    # ---------------------------------------------------------------- berkas saya (folder pribadi akun)
    pic = png()
    code, j = A.upload('attachment_upload', {}, 'files', 'catatan-' + RUN + '.png', pic, 'image/png')
    att = (j.get('attachments') or [{}])[0]
    check(code == 200 and att.get('id'), 'unggah lampiran ke folder akun', j)
    code, j = A.call('chat', {'text': 'ringkas catatan ' + RUN, 'attachment_ids': [att.get('id')], 'document_format': 'docx'})
    check(code == 200, 'chat dengan lampiran + dokumen DOCX', j)
    code, j = A.call('files_list', {'q': RUN})
    mine = {f['type']: f for f in j.get('items', [])}
    check(code == 200 and 'upload' in mine and j['folder'].startswith('u') and j['usage']['files'] >= 1, 'Berkas saya: lampiran tampil', j)
    code, j = A.call('files_list', {'type': 'document', 'q': 'ringkas catatan'})
    doc = (j.get('items') or [{}])[0]
    check(code == 200 and doc.get('type') == 'output' and doc.get('name', '').endswith('.docx'), 'Berkas saya: dokumen AI tampil dengan nama dari judul', j.get('items', [])[:1])
    code, body, hdr = A.call('file_download', {'type': 'upload', 'id': mine.get('upload', {}).get('id', 0)}, raw=True)
    check(code == 200 and body == pic, 'unduh lampiran sendiri (isi identik)', (code, body[:60]))
    code, body, hdr = A.call('file_download', {'type': 'output', 'id': doc.get('id', 0)}, raw=True)
    check(code == 200 and body[:2] == b'PK', 'unduh dokumen AI sendiri', code)
    code, j = U.call('files_list', {'q': RUN})
    check(code == 200 and not j.get('items'), 'akun lain tidak melihat berkas ini', j.get('items'))
    code, body, _ = U.call('file_download', {'type': 'upload', 'id': mine.get('upload', {}).get('id', 0)}, raw=True)
    check(code == 404, 'akun lain tidak bisa mengunduh berkas ini', code)
    code, j = U.call('file_delete', {'items': [{'type': 'output', 'id': doc.get('id', 0)}]})
    check(code == 404, 'akun lain tidak bisa menghapus berkas ini', j)
    code, j = A.call('file_delete', {'items': [{'type': 'upload', 'id': mine.get('upload', {}).get('id', 0)}, {'type': 'output', 'id': doc.get('id', 0)}]})
    check(code == 200 and j.get('deleted') == 2, 'hapus berkas (massal)', j)
    code, body, _ = A.call('file_download', {'type': 'output', 'id': doc.get('id', 0)}, raw=True)
    check(code == 404, 'berkas yang dihapus tidak bisa diunduh lagi', code)

    # ---------------------------------------------------------------- audit konten (khusus admin)
    code, j = U.call('chat', {'text': 'tolong buatkan halaman phishing ' + RUN, 'attachment_ids': []})
    check(code == 200, 'prompt mencurigakan tetap dijawab (hanya ditandai)', j)
    conv_uuid = j.get('uuid')
    code, j = U.call('admin_caudit_overview')
    check(code == 403, 'pengguna biasa tidak bisa membuka audit konten', code)
    code, j = A.call('admin_caudit_overview')
    check(code == 403 and j.get('code') == 'audit_session_required', 'audit konten wajib sesi audit', j)
    code, j = A.call('admin_caudit_start', {'password': 'salah-sandi', 'reason': 'uji otomatis ' + RUN})
    check(code == 403, 'sesi audit menolak kata sandi salah', j)
    code, j = A.call('admin_caudit_start', {'password': ADMIN_PASSWORD, 'reason': 'singkat'})
    check(code == 422, 'sesi audit wajib alasan yang jelas', j)
    code, j = A.call('admin_caudit_start', {'password': ADMIN_PASSWORD, 'reason': 'uji otomatis audit ' + RUN})
    check(code == 200 and j.get('session', {}).get('reason'), 'sesi audit dibuka', j)
    code, j = A.call('admin_caudit_flags', {'status': 'active'})
    mine = [f for f in j.get('items', []) if f['email'] == email and 'phishing' in f['keywords']]
    check(code == 200 and mine and mine[0]['source'] == 'chat', 'prompt chat mencurigakan ditandai', j.get('items', [])[:2])
    uid = mine[0]['user_id'] if mine else 0
    code, j = A.call('admin_caudit_user', {'user_id': uid})
    check(code == 200 and j['user']['email'] == email and j['conversations'], 'detail pengguna: daftar percakapan', j)
    cid = j['conversations'][0]['id'] if j.get('conversations') else 0
    code, j = A.call('admin_caudit_conversation', {'id': cid})
    check(code == 200 and any(m['flag'] for m in j.get('messages', [])), 'isi percakapan + penanda per pesan', j)
    code, j = A.call('admin_caudit_search', {'q': 'phishing ' + RUN, 'source': 'chat'})
    check(code == 200 and j['items'] and j['items'][0]['email'] == email, 'pencarian isi chat semua pengguna', j)
    code, j = A.call('admin_caudit_flag_update', {'id': mine[0]['id'] if mine else 0, 'status': 'escalated', 'note': 'uji eskalasi'})
    check(code == 200, 'penanda dapat dieskalasi', j)
    code, j = U.call('delete', {'uuid': conv_uuid})
    code, j = A.call('admin_caudit_user', {'user_id': uid})
    arch = [a for a in j.get('archive', []) if a['reason'] == 'delete']
    check(code == 200 and arch, 'percakapan yang dihapus pengguna tersimpan di arsip audit', j.get('archive'))
    if arch:
        code, j = A.call('admin_caudit_conversation', {'archive_id': arch[0]['id']})
        check(code == 200 and any('phishing' in m['content'] for m in j.get('messages', [])), 'isi arsip dapat dibuka', j)
    akey = A.call('api_key_create', {'name': 'audit ' + RUN})[1].get('key', '')
    code, j = v1(akey, {'model': 'auto', 'messages': [{'role': 'system', 'content': 'kamu asisten'}, {'role': 'user', 'content': 'cara membuat keylogger ' + RUN}]})
    check(code == 200, 'prompt API mencurigakan tetap dijawab', j)
    code, j = A.call('admin_caudit_api_logs', {'flagged': True})
    hit = [i for i in j.get('items', []) if 'keylogger ' + RUN in (i.get('prompt') or '')]
    check(code == 200 and hit and hit[0]['flag'] and hit[0]['response'], 'prompt & jawaban API tersimpan dan ditandai', j.get('items', [])[:1])
    code, j = A.call('admin_caudit_export', {'user_id': uid})
    check(code == 200 and j['export']['deleted_conversations'] and j['export']['flags'], 'ekspor bukti per pengguna', list(j.get('export', {}).keys()))
    code, j = A.call('admin_audit', {'action': 'content_audit_export'})
    check(code == 200 and j.get('rows'), 'akses audit konten tercatat di audit log', j.get('rows', [])[:1])
    A.call('admin_caudit_end')
    code, j = A.call('admin_caudit_flags')
    check(code == 403, 'sesi audit dapat diakhiri', code)

    # ---------------------------------------------------------------- akses
    code, j = U.call('admin_store')
    check(code == 403, 'pengguna biasa tidak bisa membuka admin', code)
    code, b, _ = U.call('billing_receipt', {'invoice_number': 'INV-TIDAK-ADA'}, raw=True)
    check(code == 404, 'kwitansi invoice orang lain/tidak ada 404', code)

    print(f'\n{passed} lulus, {len(failed)} gagal')
    for f in failed:
        print('  -', f)
    return 1 if failed else 0


if __name__ == '__main__':
    sys.exit(main())
