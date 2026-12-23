#!/usr/bin/env python3
"""
Tes HTTP modul 1.24.0: personalisasi & memori, template prompt, proyek + basis pengetahuan, kuota penyimpanan,
notifikasi & pengumuman, peran staf, template email, webhook, dan pembuat dokumen XLSX/DOCX.
Butuh server lokal + provider tiruan seperti smoke_test.py.

Jalankan:  SMOKE_ADMIN_PASSWORD=... python3 tests/api/modules_test.py
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import smoke_test as S  # noqa: E402

check = S.check
RUN = S.RUN


def new_user(prefix):
    c = S.Client()
    c.call('session', get=True)
    email = f'{prefix}-{RUN}@contoh.test'
    pw = 'Uji-Modul-2026!' + RUN
    code, j = c.call('register', {'email': email, 'password': pw})
    check(code in (200, 201), f'registrasi {prefix}', j)
    code, j = c.login(email, pw)
    check(code == 200, f'login {prefix}', j)
    return c, email


def main():
    if not S.ADMIN_PASSWORD:
        print('Isi SMOKE_ADMIN_PASSWORD.')
        return 2
    A = S.Client()
    code, j = A.login(S.ADMIN_EMAIL, S.ADMIN_PASSWORD)
    check(code == 200, 'login admin', j)
    A.call('admin_settings_save', {'values': {'app.registration_open': True, 'ai.memory_enabled': True}})

    U, email = new_user('modul')
    code, j = U.call('session', get=True)
    check(j['user']['staff'] is False and j['user']['staff_pages'] == [], 'sesi pengguna biasa: bukan staf', j['user'])

    # ---------------------------------------------------------------- personalisasi & memori
    code, j = U.call('me_profile_save', {'about': 'Saya pemilik toko kue di Medan.', 'style': 'Jawab singkat dengan poin-poin.', 'memory_enabled': True})
    check(code == 200, 'simpan instruksi khusus', j)
    code, j = U.call('memory_save', {'content': 'Nama toko saya Kue Rasa ' + RUN})
    check(code == 200 and j['memories'], 'tambah memori manual', j)
    mem_id = j.get('id')
    code, j = U.call('chat', {'text': 'Ingat bahwa warna favorit saya hijau zamrud ' + RUN})
    check(code == 200, 'chat "ingat bahwa …" dijawab', j)
    code, j = U.call('me_profile')
    contents = [m['content'] for m in j.get('memories', [])]
    check(any('hijau zamrud' in c for c in contents) and any(m['source'] == 'chat' for m in j['memories']), 'memori otomatis dari chat tersimpan', contents)
    check(j.get('about', '').startswith('Saya pemilik'), 'instruksi khusus terbaca kembali', j)
    code, j = U.call('memory_save', {'content': ''})
    check(code == 422, 'memori kosong ditolak', j)
    code, j = U.call('memory_delete', {'id': mem_id})
    check(code == 200 and all(m['id'] != mem_id for m in j['memories']), 'hapus memori', j)

    # ---------------------------------------------------------------- template prompt
    code, j = U.call('prompt_save', {'title': 'Ringkas rapat', 'body': 'Ringkas notulen berikut menjadi poin keputusan dan tindak lanjut:\n\n'})
    check(code == 200 and j['prompts'], 'buat template prompt', j)
    pid = j.get('id')
    code, j = U.call('prompt_use', {'id': pid})
    code, j = U.call('prompt_list')
    check(code == 200 and j['prompts'][0]['uses'] == 1, 'pemakaian template dihitung', j)
    code, j = U.call('prompt_save', {'title': '', 'body': 'x'})
    check(code == 422, 'template tanpa judul ditolak', j)

    # ---------------------------------------------------------------- proyek + basis pengetahuan
    code, j = U.call('project_save', {'name': 'Toko Kue', 'description': 'Operasional toko', 'instructions': 'Selalu sebutkan harga dalam Rupiah.', 'color': 'teal'})
    check(code == 200 and j['project']['uuid'], 'buat proyek', j)
    puuid = j['project']['uuid']
    kb = ('Daftar harga Kue Rasa ' + RUN + '\n\nBolu pandan Rp 85.000 per loyang.\nKue lapis legit Rp 320.000 per loyang.\n'
          'Jam buka toko: Senin–Sabtu pukul 08.00–20.00, Minggu tutup.\n\nKebijakan pengembalian: pesanan dapat dibatalkan paling lambat 24 jam sebelumnya.\n') * 3
    code, j = U.upload('project_file_upload', {'uuid': puuid}, 'files', 'harga.txt', kb.encode(), 'text/plain')
    check(code == 200 and j['file']['chunks'] >= 1, 'unggah file pengetahuan (TXT)', j)
    fid = j.get('file', {}).get('id')
    code, j = U.upload('project_file_upload', {'uuid': puuid}, 'files', 'x.exe', b'MZ\x90\x00fake', 'application/octet-stream')
    check(code == 422, 'file executable ditolak di basis pengetahuan', j)
    code, j = U.call('project_search', {'uuid': puuid, 'q': 'berapa harga lapis legit?'})
    check(code == 200 and j['results'] and 'lapis legit' in j['results'][0]['excerpt'].lower(), 'pencarian basis pengetahuan relevan', j)
    code, j = U.call('chat', {'text': 'Berapa harga kue lapis legit? ' + RUN, 'project': puuid})
    check(code == 200 and j.get('uuid'), 'chat di dalam proyek', j)
    conv = j.get('uuid')
    code, j = U.call('messages', {'uuid': conv})
    check(code == 200 and (j['conversation'].get('project') or {}).get('uuid') == puuid, 'percakapan tercatat di proyek', j.get('conversation'))
    code, j = U.call('list', {'project': puuid})
    check(code == 200 and [c['uuid'] for c in j['conversations']] == [conv], 'daftar percakapan per proyek', j)
    code, j = U.call('project_get', {'uuid': puuid})
    check(code == 200 and j['files'] and j['conversations'], 'detail proyek: file & percakapan', j)
    code, j = U.call('conversation_move', {'conversation': conv, 'uuid': ''})
    check(code == 200 and j['project'] is None, 'keluarkan percakapan dari proyek', j)
    code, j = U.call('conversation_move', {'conversation': conv, 'uuid': puuid})
    check(code == 200 and j['project']['uuid'] == puuid, 'pindahkan percakapan ke proyek', j)

    O, _ = new_user('lain')
    code, j = O.call('project_get', {'uuid': puuid})
    check(code == 404, 'proyek orang lain tidak dapat dibuka', code)
    code, j = O.call('chat', {'text': 'halo', 'project': puuid})
    check(code == 404, 'chat ke proyek orang lain ditolak', code)
    code, j = O.call('conversation_move', {'conversation': conv, 'uuid': ''})
    check(code == 404, 'percakapan orang lain tidak dapat dipindah', code)

    # Batas proyek paket gratis (3).
    for i in range(2):
        U.call('project_save', {'name': 'Proyek ' + str(i)})
    code, j = U.call('project_save', {'name': 'Kelebihan'})
    check(code in (402, 403, 429) and j.get('feature') == 'projects', 'batas jumlah proyek paket gratis', (code, j))

    # ---------------------------------------------------------------- penyimpanan
    code, j = U.call('storage_status')
    check(code == 200 and j['limit'] == 200 * 1048576 and j['retention_days'] == 90 and j['breakdown']['knowledge'] > 0, 'status penyimpanan & masa simpan paket gratis', j)
    code, j = U.call('project_file_delete', {'uuid': puuid, 'file_id': fid})
    check(code == 200, 'hapus file pengetahuan', j)
    code, j = U.call('project_delete', {'uuid': puuid})
    check(code == 200, 'hapus proyek (percakapan tetap)', j)
    code, j = U.call('messages', {'uuid': conv})
    check(code == 200 and j['conversation']['project'] is None, 'percakapan tetap ada setelah proyek dihapus', j.get('conversation'))

    # ---------------------------------------------------------------- pengumuman & notifikasi
    code, j = A.call('admin_announcement_save', {'title': 'Pemeliharaan ' + RUN, 'body': 'Server dipelihara Minggu 01.00 WIB.', 'level': 'warning', 'audience': 'all'})
    check(code == 200 and j['id'], 'admin membuat pengumuman', j)
    ann = j.get('id')
    code, j = A.call('admin_announcement_save', {'title': 'x', 'body': 'y', 'link': 'javascript:alert(1)'})
    check(code == 422, 'tautan pengumuman berbahaya ditolak', j)
    code, j = U.call('notification_list')
    keys = [i['key'] for i in j.get('items', [])]
    check(code == 200 and ('a%d' % ann) in keys and any(b['id'] == ann for b in j['banners']) and j['unread'] >= 1, 'pengumuman tampil di notifikasi & banner', j)
    code, j = U.call('announcement_dismiss', {'id': ann})
    code, j = U.call('notification_list')
    check(not any(b['id'] == ann for b in j['banners']), 'banner dapat ditutup', j['banners'])
    code, j = U.call('notification_read', {'all': True})
    check(code == 200 and j['unread'] == 0, 'tandai semua dibaca', j)
    code, j = U.call('admin_announcement_save', {'title': 'hack', 'body': 'x'})
    check(code == 403, 'pengguna biasa tidak bisa membuat pengumuman', code)

    # Tiket dibalas → notifikasi pengguna.
    code, j = U.call('support_create', {'subject': 'Tanya modul ' + RUN, 'category': 'technical', 'body': 'Halo admin, tolong bantu.'})
    tnum = (j.get('ticket') or {}).get('number')
    code, j = A.call('notification_list')
    check(any(i['type'] == 'ticket_new' for i in j.get('items', [])), 'tiket baru memberi notifikasi ke admin', [i['type'] for i in j.get('items', [])][:5])
    code, j = A.call('admin_support_reply', {'number': tnum, 'body': 'Sudah kami bantu ya.'})
    check(code == 200, 'admin membalas tiket', j)
    code, j = U.call('notification_list')
    check(any(i['type'] == 'ticket_reply' for i in j.get('items', [])), 'balasan tiket muncul di notifikasi', [i['type'] for i in j.get('items', [])])

    # ---------------------------------------------------------------- peran staf
    S2, semail = new_user('staf')
    code, j = A.call('admin_list')
    sid = next((u['id'] for u in j['users'] if u['email'] == semail), 0)
    code, j = A.call('user_update', {'id': sid, 'role': 'support', 'active': 1})
    check(code == 200, 'admin menjadikan pengguna staf dukungan', j)
    S2 = S.Client()
    code, j = S2.login(semail, 'Uji-Modul-2026!' + RUN)
    code, j = S2.call('session', get=True)
    check(j['user']['role'] == 'support' and 'tickets' in j['user']['staff_pages'], 'sesi staf memuat halaman yang diizinkan', j['user'])
    code, j = S2.call('admin_support_list')
    check(code == 200, 'staf dukungan membuka tiket', code)
    code, j = S2.call('admin_list')
    check(code == 200 and j.get('limited') and j['providers'] == [], 'staf melihat daftar pengguna tanpa data provider', list(j.keys()))
    code, j = S2.call('admin_settings')
    check(code == 403, 'staf dukungan tidak bisa membuka pengaturan sistem', code)
    code, j = S2.call('admin_payment_list')
    check(code == 403, 'staf dukungan tidak bisa membuka pembayaran', code)
    code, j = S2.call('user_update', {'id': sid, 'role': 'admin'})
    check(code == 403, 'staf tidak bisa menaikkan perannya sendiri', code)
    code, j = S2.call('admin_staff_home')
    check(code == 200 and 'tickets_open' in j and 'payments_pending' not in j, 'beranda staf sesuai peran', j)
    A.call('user_update', {'id': sid, 'role': 'finance', 'active': 1})
    S2 = S.Client()
    S2.login(semail, 'Uji-Modul-2026!' + RUN)
    code, j = S2.call('admin_payment_list')
    check(code == 200, 'staf keuangan membuka pembayaran', code)
    code, j = S2.call('admin_support_list')
    check(code == 403, 'staf keuangan tidak membuka tiket', code)
    code, j = A.call('user_update', {'id': sid, 'role': 'superuser'})
    check(code == 422, 'peran tidak dikenal ditolak', j)

    # ---------------------------------------------------------------- template email
    code, j = A.call('admin_email_templates')
    codes = [t['code'] for t in j.get('templates', [])]
    check(code == 200 and 'password_reset' in codes and 'layout' in codes, 'daftar template email', codes)
    code, j = A.call('admin_email_template_save', {'code': 'password_reset', 'subject': 'Atur ulang sandi {{app_name}}', 'body': 'Halo {{email}}, tanpa tautan'})
    check(code == 422, 'template reset tanpa {{link}} ditolak', j)
    code, j = A.call('admin_email_template_save', {'code': 'password_reset', 'subject': 'Atur ulang sandi ' + RUN, 'body': 'Halo {{email}}!\nKlik: {{link}}'})
    check(code == 200 and next(t for t in j['templates'] if t['code'] == 'password_reset')['customized'], 'simpan template email kustom', j)
    code, j = A.call('admin_email_template_preview', {'code': 'password_reset'})
    check(code == 200 and RUN in j['subject'] and 'pelanggan@contoh.id' in j['body'] and '#reset=' in j['body'], 'pratinjau template dengan data contoh', j)
    code, j = A.call('admin_email_template_preview', {'code': 'layout', 'subject': '{{subject}}', 'body': '== {{content}} =='})
    check(code == 200 and j['body'].startswith('=='), 'pratinjau draf tanpa menyimpan', j)
    code, j = A.call('admin_email_template_reset', {'code': 'password_reset'})
    check(code == 200 and not next(t for t in j['templates'] if t['code'] == 'password_reset')['customized'], 'kembalikan template bawaan', j)

    # ---------------------------------------------------------------- webhook
    code, j = U.call('webhook_list')
    check(code == 200 and j['enabled'] is False, 'webhook tidak tersedia di paket gratis', j)
    code, j = U.call('webhook_save', {'url': 'https://contoh.test/hook', 'events': ['ping']})
    check(code in (402, 403), 'buat webhook di paket gratis ditolak', (code, j))
    code, ws = U.call('workspace_list')
    wsu = next((w['uuid'] for w in ws.get('workspaces', []) if w.get('current') or w.get('is_current')), (ws.get('workspaces') or [{}])[0].get('uuid'))
    A.call('admin_subscription_set', {'workspace_uuid': wsu, 'plan_code': 'pro', 'months': 1, 'status': 'active'})
    code, j = U.call('webhook_save', {'url': 'http://contoh.test/hook', 'events': ['ping']})
    check(code == 422, 'webhook wajib HTTPS', j)
    code, j = U.call('webhook_save', {'url': 'https://127.0.0.1/hook', 'events': ['ping']})
    check(code == 422, 'webhook ke IP lokal ditolak (SSRF)', j)
    code, j = U.call('webhook_save', {'url': 'https://localhost/hook', 'events': ['invoice.paid']})
    check(code == 422, 'webhook ke localhost ditolak', j)
    code, j = U.call('webhook_save', {'url': 'https://github.com/webhook-uji-' + RUN, 'events': ['invoice.paid', 'api_key.created', 'tidak.ada'], 'description': 'uji'})
    if code == 200:
        check(j['secret'].startswith('whsec_') and j['webhook']['events'] == ['invoice.paid', 'api_key.created'], 'buat webhook (rahasia ditampilkan sekali)', j)
        hid = j['webhook']['id']
        code, j = U.call('api_key_create', {'name': 'wh ' + RUN})
        code, j = U.call('webhook_deliveries', {'id': hid})
        check(code == 200 and any(d['event'] == 'api_key.created' for d in j['deliveries']), 'event api_key.created masuk antrean webhook', j)
        code, j = U.call('webhook_rotate', {'id': hid})
        check(code == 200 and j['secret'].startswith('whsec_'), 'rotasi rahasia webhook', j)
        code, j = O.call('webhook_deliveries', {'id': hid})
        check(code == 404, 'webhook workspace lain tidak terlihat', code)
        code, j = U.call('webhook_delete', {'id': hid})
        check(code == 200, 'hapus webhook', j)
    else:
        print('lewati  webhook publik (DNS tidak tersedia di lingkungan ini):', j)

    # ---------------------------------------------------------------- dokumen pintar
    code, j = U.call('chat', {'text': 'Buatkan tabel anggaran ' + RUN, 'document_format': 'xlsx'})
    check(code == 200 and (j.get('document') or {}).get('name', '').endswith('.xlsx'), 'chat menghasilkan XLSX', j.get('document'))
    code, j = U.call('chat', {'text': 'Buatkan laporan singkat ' + RUN, 'document_format': 'docx'})
    check(code == 200 and (j.get('document') or {}).get('name', '').endswith('.docx'), 'chat menghasilkan DOCX', j.get('document'))

    # 1.29.1: pertanyaan info terkini diarahkan ke pencarian web walau tanpa kata kunci riset
    # (di lingkungan uji mesin pencari belum diatur, jadi jawabannya memuat catatan pencarian web)
    code, j = U.call('chat', {'text': 'berapa harga emas hari ini? ' + RUN})
    check(code == 200 and bool(j.get('research_error')), 'pertanyaan info terkini memicu pencarian web', (code, j.get('research_error'), j.get('skill')))
    code, j = U.call('chat', {'text': 'siapa itu Budi Santoso, S.Kom., M.Kom'})
    check(code == 200 and bool(j.get('research_error')), 'pertanyaan tentang orang tertentu memicu pencarian web', (code, j.get('research_error')))
    code, j = U.call('chat', {'text': 'buat kajian mendalam dampak AI pada UMKM'})
    check(code == 200 and bool(j.get('research_error')), 'permintaan kajian mendalam memicu pencarian web', (code, j.get('research_error')))
    code, j = U.call('chat', {'text': 'jelaskan proses fotosintesis secara singkat ' + RUN})
    check(code == 200 and not j.get('research_error') and not j.get('sources'), 'pertanyaan biasa tidak memicu pencarian web', (code, j.get('research_error')))

    # 1.29: perpaduan warna dari pesan pengguna dipakai di PPTX
    code, j = U.call('chat', {'text': 'Buatkan presentasi singkat pakai warna #0F4C81 dan #F2A900 ' + RUN, 'document_format': 'pptx'})
    conv_ppt = j.get('uuid') or (j.get('conversation') or {}).get('uuid')
    mid = (j.get('document') or {}).get('message_id') or j.get('message_id') or j.get('assistant_id')
    if conv_ppt and not mid:
        _, g = U.call('messages', {'uuid': conv_ppt})
        mid = (g.get('documents') or [{}])[-1].get('message_id', 0)
    code2, body, _ = U.call('document_download', {'uuid': conv_ppt, 'message_id': mid}, raw=True)
    xml = b''
    if code2 == 200 and body[:2] == b'PK':
        import io, zipfile
        with zipfile.ZipFile(io.BytesIO(body)) as z:
            xml = b''.join(z.read(n) for n in z.namelist() if n.startswith('ppt/slides/slide'))
    check(code == 200 and b'0F4C81' in xml and b'F2A900' in xml, 'PPTX memakai perpaduan warna yang diminta pengguna', (code, code2, len(xml)))

    # ---------------------------------------------------------------- 1.25: profil wajib, foto profil, email oleh admin, WIB
    P = S.Client()
    P.call('session', get=True)
    pemail = f'profil-{RUN}@contoh.test'
    ppw = 'Uji-Modul-2026!' + RUN
    P.call('register', {'email': pemail, 'password': ppw})
    P.call('login', {'email': pemail, 'password': ppw})  # tanpa complete_profile: uji gerbang profil
    code, j = P.call('session', get=True)
    check((j.get('user') or {}).get('profile_required') is True, 'akun baru wajib melengkapi profil', j.get('user'))
    code, j = P.call('chat', {'text': 'halo ' + RUN})
    check(code == 428 and j.get('profile_required'), 'chat ditolak sebelum profil lengkap (428)', (code, j))
    code, j = P.call('region_list', get=True)
    check(code == 200 and len(j.get('provinces', [])) == 38 and len(j.get('countries', [])) > 200, 'data wilayah: 38 provinsi & daftar negara', len(j.get('provinces', [])))
    code, j = P.call('profile_update', {'gender': 'female', 'country': 'ID', 'province_code': '12', 'city_code': '3171'})
    check(code == 422 and j.get('field') == 'city_code', 'kab/kota di luar provinsi ditolak', j)
    code, j = P.call('profile_update', {'gender': 'female', 'country': 'ID', 'province_code': '12', 'city_code': '1275'})
    check(code == 200 and j['user']['profile_complete'] and j['user']['city'] == 'Kota Binjai', 'profil Indonesia disimpan', j.get('user'))
    code, j = P.call('profile_update', {'gender': 'male', 'country': 'MY', 'province': 'Selangor', 'city': 'Shah Alam'})
    check(code == 200 and j['user']['country'] == 'MY' and j['user']['city'] == 'Shah Alam', 'profil luar negeri (isian bebas)', j.get('user'))
    code, j = P.call('chat', {'text': 'halo ' + RUN})
    check(code == 200, 'chat jalan setelah profil lengkap', code)
    code, j = P.upload('avatar_upload', {}, 'avatar', 'foto.png', S.png(120, 90), 'image/png')
    aurl = (j.get('user') or {}).get('avatar_url') or ''
    check(code == 200 and aurl.startswith('/?action=avatar'), 'unggah foto profil', j)
    code, body, headers = P.call(aurl.split('action=', 1)[1], get=True, raw=True) if aurl else (0, b'', {})
    check(code == 200 and body[:4] == b'RIFF' and 'image/webp' in (headers.get('Content-Type') or ''), 'foto profil disajikan sebagai WebP 256px', (code, body[:12]))
    code, j = P.upload('avatar_upload', {}, 'avatar', 'bukan.png', b'<?php echo 1; ?>', 'image/png')
    check(code == 422, 'berkas palsu ditolak sebagai foto profil', (code, j))
    code, body, _ = S.Client().call(aurl.split('action=', 1)[1], get=True, raw=True) if aurl else (0, b'', {})
    check(code in (401, 403, 404), 'foto profil tidak bisa diakses tanpa login', code)
    code, j = P.call('admin_user_email', {'id': 1, 'email': 'x-' + pemail, 'password': ppw})
    check(code == 403, 'pengguna tidak bisa memakai ganti email admin', code)
    code, j = A.call('admin_list')
    pid = next((u['id'] for u in j.get('users', []) if u['email'] == pemail), 0)
    prow = next((u for u in j.get('users', []) if u['email'] == pemail), {})
    check(bool(prow.get('avatar_url')) and 'Shah Alam' in (prow.get('profile') or ''), 'admin melihat foto & ringkasan profil', prow.get('profile'))
    code, j = A.call('admin_user_email', {'id': pid, 'email': 'baru-' + pemail, 'password': 'salah'})
    check(code in (401, 403), 'ganti email butuh kata sandi admin', code)
    code, j = A.call('admin_user_email', {'id': pid, 'email': S.ADMIN_EMAIL, 'password': S.ADMIN_PASSWORD})
    check(code == 409, 'email yang sudah dipakai ditolak', code)
    code, j = A.call('admin_user_email', {'id': pid, 'email': 'baru-' + pemail, 'password': S.ADMIN_PASSWORD})
    check(code == 200, 'admin mengganti email pengguna', j)
    code, j = A.call('admin_user_verify', {'id': pid})
    check(code == 200, 'admin verifikasi email manual', j)
    code, j = S.Client().login('baru-' + pemail, ppw)
    check(code == 200, 'pengguna masuk dengan email baru', code)
    code, j = U.call('member_dashboard')
    per = j.get('period') or {}
    check(code == 200 and per.get('timezone') == 'WIB' and per.get('kind') in ('month', 'cycle'), 'dasbor: periode kuota WIB', per)

    # ---- 1.26: OCR lampiran di latar belakang
    import time
    sample = open(os.path.join(os.path.dirname(__file__), 'fixtures', 'ocr-sample.png'), 'rb').read()
    t0 = time.time()
    code, j = A.upload('attachment_upload', {}, 'files', 'ocr-sample.png', sample, 'image/png')
    att = (j.get('attachments') or [{}])[0]
    check(code == 200 and 'processing' in att, 'upload gambar: kolom processing ada', j)
    if att.get('processing'):
        check(time.time() - t0 < 3, 'upload gambar langsung selesai (OCR di latar belakang)', round(time.time() - t0, 2))
        status = att
        for _ in range(60):
            code, st = A.call('attachment_status&ids=' + att['id'], get=True)
            status = (st.get('attachments') or [{}])[0]
            if not status.get('processing'):
                break
            time.sleep(0.5)
        check(status.get('processing') is False and status.get('ocr') is True and status.get('text_extracted') is True, 'OCR latar belakang selesai', status)
        code, j = A.upload('attachment_upload', {}, 'files', 'ocr-sample.png', sample, 'image/png')
        aid = j['attachments'][0]['id']
        code, j = A.call('chat', {'text': 'ringkas', 'attachment_ids': [aid]})
        check(code == 200 and 'hasil OCR' in j.get('answer', '') and 'Pekanbaru' in j.get('answer', ''), 'chat langsung setelah upload menunggu teks OCR', j.get('answer', '')[:200])
    else:
        check(att.get('text_extracted') is not None, 'tanpa OCR latar belakang: hasil ekstraksi langsung', att)
    code, st = A.call('attachment_status&ids=' + ('0' * 32), get=True)
    check(code == 200 and st.get('attachments') == [], 'status lampiran milik orang lain/tidak ada: kosong', st)

    print(f'\n{S.passed} lulus, {len(S.failed)} gagal')
    for f in S.failed:
        print('  -', f)
    return 1 if S.failed else 0


if __name__ == '__main__':
    sys.exit(main())
