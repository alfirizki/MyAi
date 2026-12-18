#!/usr/bin/env python3
"""Smoke test API Chat AI. Pakai: CHATAI_ADMIN_PASSWORD=... [CHATAI_URL=...] [CHATAI_MOCK_PROVIDER=1] python3 tools/smoke-test.py
PERHATIAN: membuat percakapan & dokumen nyata (memakai token provider). Jalankan di staging, bukan produksi."""
import json, sys, urllib.request, http.cookiejar
import os
B=os.environ.get('CHATAI_URL','http://localhost:8080/')
EMAIL=os.environ.get('CHATAI_ADMIN_EMAIL','admin@chatai.local')
PASS=os.environ['CHATAI_ADMIN_PASSWORD']
cj=http.cookiejar.CookieJar(); op=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(cj))
csrf=''
def call(a, d=None, get=False, raw=False):
    global csrf
    req=urllib.request.Request(B+'?action='+a, data=None if get else json.dumps(d or {}).encode(), method='GET' if get else 'POST',
        headers={'Content-Type':'application/json','X-CSRF-Token':csrf})
    try: r=op.open(req); code=r.status; body=r.read()
    except urllib.error.HTTPError as e: code=e.code; body=e.read()
    if raw: return code, body
    j=json.loads(body)
    if isinstance(j,dict) and j.get('csrf'): csrf=j['csrf']
    return code, j
def show(a,d=None,**k):
    c,j=call(a,d,**k); print(a,c,json.dumps(j,ensure_ascii=False)[:300]); return j
show('session',get=True)
show('login',{'email':'admin@chatai.local','password':'salah-salah-salah'})
show('login',{'email':EMAIL,'password':PASS})
show('session',get=True)
if os.environ.get('CHATAI_MOCK_PROVIDER'): show('provider_save',{'id':0,'name':'Mock','url':'http://127.0.0.1:9090/v1','key':'mock-key','active':1})
al=show('admin_list')
mid=[m for m in al['models'] if m['upstream']=='mock-chat'][0]['id'] if os.environ.get('CHATAI_MOCK_PROVIDER') else None
if mid: show('model_default',{'id':mid})
show('token_status')
r=show('chat',{'text':'Halo, apa kabar?','attachment_ids':[],'document_format':''})
uuid=r['uuid']
show('chat',{'text':'Buat presentasi','attachment_ids':[],'document_format':'pptx','uuid':uuid})
show('list',{})
m=show('messages',{'uuid':uuid})
for d in m['documents']:
    c,b=call('document_download',{'message_id':d['message_id']},raw=True); print('download',c,len(b),b[:4])
for f in ['txt','pdf','docx','xlsx']:
    r=show('chat',{'text':'Buat dokumen '+f,'attachment_ids':[],'document_format':f,'uuid':uuid})
    c,b=call('document_download',{'message_id':r['document']['message_id']},raw=True); print(' ->',f,c,len(b),b[:5])
show('conversation_update',{'uuid':uuid,'title':'Judul baru','pinned':True})
show('conversation_share_create',{'uuid':uuid,'ttl_seconds':86400})
show('token_report',{'month':'2026-12'})
show('admin_health'); show('admin_backup_migration_status'); show('admin_audit',{})
show('admin_token_inflight',{'mode':'inspect'}); show('billing_status'); show('billing_workspace_status')
show('workspace_list'); show('workspace_members'); show('totp_status'); show('session_devices'); show('login_history')
show('nope_action')
c,j=call('list',{},); 
print('mail', call('mail_status',get=True))
