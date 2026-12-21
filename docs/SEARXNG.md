# Memasang SearXNG di server Linux terpisah

SearXNG adalah mesin pencari meta yang dipasang sendiri dan **gratis tanpa API key**. Ia mengambil hasil dari Google, Bing, DuckDuckGo, dan lainnya, lalu dipakai skill **Riset** di aplikasi ini.

Ringkasnya:

```
Aplikasi Chat AI ──https + Basic Auth──▶ cari.domain-anda (Caddy) ──▶ SearXNG (Docker, 127.0.0.1:8888)
```

Syarat dari sisi aplikasi:

- URL harus **https** dan host-nya harus beralamat **IP publik**. Alamat `http://`, `localhost`, dan IP LAN (192.168.x.x, 10.x.x.x) ditolak demi keamanan (anti-SSRF).
- Format **json** harus aktif di SearXNG.

Kebutuhan: server Linux (Debian/Ubuntu, minimal 1 GB RAM), domain/subdomain yang diarahkan ke IP server (record A, mis. `cari.domain-anda`), serta port 80 dan 443 terbuka.

## 1. Pasang Docker

```bash
curl -fsSL https://get.docker.com | sudo sh
```

## 2. Konfigurasi SearXNG

```bash
sudo mkdir -p /opt/searxng/config && cd /opt/searxng
```

Buat `/opt/searxng/config/settings.yml`. Ganti `secret_key` dengan hasil perintah `openssl rand -hex 32`:

```yaml
use_default_settings: true
server:
  secret_key: "GANTI-dengan-hasil-openssl-rand-hex-32"
  limiter: false          # akses dibatasi Basic Auth di Caddy, bukan oleh limiter
  image_proxy: false
search:
  safe_search: 1
  formats:
    - html
    - json                # WAJIB: aplikasi membaca hasil dalam format JSON
```

Buat `/opt/searxng/docker-compose.yml`:

```yaml
services:
  searxng:
    image: docker.io/searxng/searxng:latest
    container_name: searxng
    restart: always
    ports:
      - "127.0.0.1:8888:8080"   # hanya dari server ini; akses luar lewat Caddy
    volumes:
      - ./config/:/etc/searxng/
      - ./data/:/var/cache/searxng/
```

Jalankan:

```bash
sudo docker compose up -d
```

Cek: perintah berikut harus mengembalikan JSON yang berisi `"results": [...]`.

```bash
curl -s "http://127.0.0.1:8888/search?q=borobudur&format=json" | head -c 300
```

## 3. HTTPS dan kata sandi dengan Caddy

Caddy membuat sertifikat HTTPS (Let's Encrypt) secara otomatis.

```bash
sudo apt install -y caddy
```

Buat hash kata sandi. Ingat kata sandi aslinya, karena nanti diisi di aplikasi:

```bash
caddy hash-password
```

Isi `/etc/caddy/Caddyfile`. Ganti domain dan hash-nya:

```
cari.domain-anda {
    basicauth {
        chatai HASH-DARI-caddy-hash-password
    }
    reverse_proxy 127.0.0.1:8888
}
```

`basicauth` dikenal oleh semua versi Caddy 2. Caddy 2.8 ke atas juga menerima `basic_auth`.

Muat ulang Caddy:

```bash
sudo systemctl reload caddy
```

Cek dari komputer lain. Tanpa login harus mendapat 401; dengan login harus mendapat JSON:

```bash
curl -s -o /dev/null -w "%{http_code}\n" "https://cari.domain-anda/search?q=tes&format=json"
```

```bash
curl -s -u chatai:KATA-SANDI "https://cari.domain-anda/search?q=tes&format=json" | head -c 300
```

## 4. Sambungkan ke aplikasi

Buka **Dashboard → Pengaturan sistem → Riset web**, lalu isi:

| Kolom | Isi |
|---|---|
| Mesin pencari utama | SearXNG |
| Mesin pencari cadangan | Wikipedia |
| URL SearXNG | `https://cari.domain-anda` |
| Engine SearXNG | `google,bing,duckduckgo` |
| Login SearXNG | `chatai:KATA-SANDI` (kata sandi asli, bukan hash) |

Klik **Simpan**, lalu **Uji pencarian** dengan mesin "SearXNG".

## Perawatan

- **Update SearXNG** (disarankan tiap bulan, karena engine Google/Bing sering berubah):

  ```bash
  cd /opt/searxng && sudo docker compose pull && sudo docker compose up -d
  ```

- **Hasil Google kosong:** Google kadang membatasi IP server dengan CAPTCHA. Bing dan DuckDuckGo biasanya tetap jalan, dan Wikipedia otomatis dipakai sebagai cadangan. Engine bisa diganti di kolom **Engine SearXNG**, mis. `bing,duckduckgo,brave,wikipedia`.
- **Log:**

  ```bash
  sudo docker logs --tail 50 searxng
  ```

- **Alternatif tanpa membuka port 80/443** (mis. server di rumah tanpa IP publik): pakai Cloudflare Tunnel (`cloudflared tunnel run --url http://127.0.0.1:8888 …`), lalu batasi aksesnya dengan WAF rule Cloudflare yang hanya mengizinkan IP server aplikasi.
