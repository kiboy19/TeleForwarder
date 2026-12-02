# Rajahemat Forward Promo (TeleForwarder)

Aplikasi web privat berbasis **Laravel 13** dan **TDLib (Python FastAPI)** untuk meneruskan (*native forward*) pesan broadcast promo bergambar beserta caption dari bot toko Telegram ke banyak grup LPM dan topik forum secara otomatis, aman, dan terjadwal menggunakan multi-akun Telegram (*userbot*).

---

## Daftar Isi

1. [Fitur Utama](#fitur-utama)
2. [Arsitektur & Tech Stack](#arsitektur--tech-stack)
3. [Struktur Direktori](#struktur-direktori)
4. [Panduan Deploy di Server VPS Ubuntu](#panduan-deploy-di-server-vps-ubuntu)
   - [Prasyarat & Spesifikasi VPS](#1-prasyarat--spesifikasi-vps)
   - [Install Docker Engine & Firewall (UFW)](#2-install-docker-engine--firewall-ufw)
   - [Clone Repository](#3-clone-repository)
   - [Konfigurasi Environment (.env)](#4-konfigurasi-environment-env)
   - [Konfigurasi Mode Akses (Domain HTTPS vs IP HTTP)](#5-konfigurasi-mode-akses-domain-https-vs-ip-http)
   - [Build Image TDLib & Jalankan Aplikasi](#6-build-image-tdlib--jalankan-aplikasi)
   - [Verifikasi Pasca-Deploy](#7-verifikasi-pasca-deploy)
5. [Panduan Penggunaan Aplikasi](#panduan-penggunaan-aplikasi)
6. [Update Aplikasi di VPS](#update-aplikasi-di-vps)
7. [Backup & Restore](#backup--restore)
8. [Troubleshooting Umum](#troubleshooting-umum)
9. [Pengembangan Lokal & Testing](#pengembangan-lokal--testing)

---

## Fitur Utama

### 1. Manajemen Multi-Akun Telegram (`/accounts`)
- Hubungkan beberapa akun Telegram secara bersamaan melalui wizard login web (**Nomor Telepon → Kode OTP → Password 2FA**).
- Setiap akun memiliki database sesi TDLib terenkripsi yang terisolasi (`/data/sessions/<account_uuid>`).
- Auto-resolve chat **Bot Toko** (`STORE_BOT_USERNAME`) sebagai sumber pesan promo.
- Kontrol penuh per akun: **Reconnect**, **Putus Koneksi**, **Logout**, **Arsipkan**, serta **Lanjutkan / Batalkan Antrean** apabila akun terjeda karena `PEER_FLOOD` atau `SESSION_REVOKED`.

### 2. Manajemen Grup Tersimpan, Forum Topik, Tag & Salin Link (`/accounts/{id}/groups`)
- Ambil daftar grup dan topik forum langsung dari akun Telegram terkait (grup/topik yang sudah tersimpan otomatis disembunyikan dari daftar pencarian agar bebas duplikasi).
- Kelompokkan grup menggunakan **Tag** khusus per akun dan tambahkan **Catatan Aturan Posting** pada tiap grup.
- **Salin Link Grup (Satuan & Massal):**
  - Tombol **Salin Link** per kartu grup dan **Salin Semua Link** (1 link per baris, mengikuti filter pencarian/tag yang sedang aktif) agar mudah ditempel ulang ke fitur **Join Grup** untuk akun lain.
  - Tombol **Sinkronkan Link Telegram** untuk mengambil link publik (`https://t.me/...`) atau tautan undangan secara otomatis; tersedia pula input manual untuk grup privat non-admin.
  - Mendukung fallback clipboard sehingga tetap berfungsi baik pada akses **HTTPS** maupun **HTTP IP**.
- Aktifkan/nonaktifkan grup sementara, atau **Hapus Grup** permanen tanpa merusak riwayat pengiriman maupun jadwal yang sudah terdaftar.

### 3. Join Grup Otomatis dari Link (`/group-joins`)
- Tempel daftar link grup Telegram (1 link per baris, maksimal 30 link per batch) mendukung format `https://t.me/username`, `t.me/+hash`, `t.me/joinchat/hash`, dan `@username`.
- Pilih satu atau beberapa akun sekaligus untuk bergabung secara otomatis di latar belakang.
- Dilengkapi pacing anti-spam (`30–60 detik` antar-join per akun), kunci antrean bersama dengan proses forward, pencatatan detail status (`Berhasil Join`, `Sudah Member`, `Menunggu Approval`, `Gagal`), penanganan otomatis `FLOOD_WAIT`, serta tombol **Batalkan Sisa Antrean**.

### 4. Pengiriman Promo & Penjadwalan Massal (`/dispatches/create`)
- **Native Forward:** Pesan diteruskan langsung menggunakan TDLib sehingga foto, caption, formatting, dan atribusi forward identik dengan forward manual di aplikasi Telegram.
- Preview langsung foto dan caption pesan terbaru dari bot toko (dengan pengecekan proteksi konten sebelum dikirim).
- Pilih tujuan berdasarkan **Tag**, **Grup Individual**, atau tombol **Pilih Semua**, dengan deduplikasi otomatis berdasarkan `(chat_id, topic_id)`.
- Dua mode pengiriman:
  - **Kirim Sekarang:** Antrean per akun dengan jeda acak aman (`3–7 detik`).
  - **Jadwalkan (WIB) — Tunggal maupun Massal:** Tambahkan **hingga 50 jadwal sekaligus** dalam satu pengiriman menggunakan tombol **`+ Tambah Jadwal (+1 Jam)`** dan **`+ Besok (Jam Sama)`**. Jadwal otomatis divalidasi (min. `+2 menit`, maks. `365 hari`, anti-duplikat) dan diurutkan dari waktu paling awal agar worker mendaftarkan jadwal terdekat lebih dulu ke Telegram.

### 5. Manajemen Jadwal & Riwayat Pengiriman (`/schedules` & `/dispatches`)
- Pesan terjadwal didaftarkan langsung ke server Telegram (*native scheduled message*), sehingga tetap terkirim meski browser ditutup.
- Pembatalan jadwal dapat dilakukan per target grup maupun seluruh sisa target dalam satu pengiriman.
- Pelacakan status otomatis lewat webhook TDLib dan rekonsiliasi berkala (`Menunggu`, `Diproses`, `Terjadwal`, `Terkirim`, `Gagal`, `Perlu Dicek`, `Dibatalkan`).
- Tersedia tombol **Periksa Ulang Telegram**, **Resolusi Manual** untuk status `Perlu Dicek`, dan **Coba Ulang Target Gagal** (*retry* khusus target gagal saja).

---

## Arsitektur & Tech Stack

Aplikasi dijalankan sebagai **6 container Docker** dengan isolasi jaringan 3 lapis:

```mermaid
flowchart LR
    User["Browser Pemilik"] -->|HTTPS 443 / HTTP 80| Caddy["caddy (Caddy 2 Reverse Proxy)"]
    subgraph edge_net["edge_net"]
        Caddy --> Web["web (Laravel 13 + Nginx/PHP-FPM)"]
    end
    subgraph internal_net["internal_net (tanpa internet)"]
        Web --> PG["postgres (PostgreSQL 16)"]
        Worker["worker (Laravel Queue)"] --> PG
        Scheduler["scheduler (Laravel Schedule)"] --> PG
        Web <-->|Internal Token & Webhook HMAC| TDLib["tdlib-service (FastAPI + libtdjson.so)"]
        Worker --> TDLib
        Scheduler --> TDLib
    end
    subgraph telegram_egress_net["telegram_egress_net"]
        TDLib -->|MTProto| Telegram["Server Telegram"]
    end
```

| Komponen | Teknologi | Fungsi |
| --- | --- | --- |
| `caddy` | Caddy 2 Alpine | Edge proxy, HTTPS otomatis (Let's Encrypt), header keamanan, blokir akses publik ke `/internal/*`. |
| `web` | PHP 8.4 + Laravel 13 + Tailwind CSS v4 + Alpine.js | Dashboard privat pemilik & penerima webhook internal TDLib. |
| `worker` | Laravel Queue (`database`) | Memproses antrean forward promo & join grup per akun secara terukur. |
| `scheduler` | Laravel Scheduler | Sinkronisasi klien TDLib (tiap 1 menit), rekonsiliasi target menggantung (tiap 2 menit), dan pembersihan cache preview (tiap 1 jam). |
| `tdlib-service` | Python 3.12 + FastAPI + `libtdjson.so` | Menjalankan sesi userbot TDLib multi-akun & mengirim event webhook ke Laravel. |
| `postgres` | PostgreSQL 16 Alpine | Penyimpanan utama akun, grup, tag, pengiriman, jadwal, riwayat, dan antrean. |

---

## Struktur Direktori

```text
.
├── apps/web/                     # Aplikasi utama Laravel 13 + Blade + Tailwind CSS + Alpine.js
├── services/tdlib-service/       # Microservice Python FastAPI + wrapper libtdjson (TDLib)
├── docker/
│   ├── caddy/Caddyfile           # Konfigurasi reverse proxy Caddy
│   ├── tdlib-base/Dockerfile     # Kompilasi C++ libtdjson.so (di-build sekali sebagai base image)
│   ├── tdlib-service/Dockerfile  # Image runtime tdlib-service
│   └── web/Dockerfile            # Image runtime web, worker, dan scheduler
├── scripts/
│   └── verify_stage4_deployment.sh # Script smoke-test keamanan & health pasca-deploy
├── docs/                         # Spesifikasi desain, perencanaan, dan runbook operasional
├── docker-compose.yml            # Orkestrasi 6 service + 3 network + 5 volume
└── .env.example                  # Template variabel environment produksi
```

---

## Panduan Deploy di Server VPS Ubuntu

### 1. Prasyarat & Spesifikasi VPS

- **OS:** Ubuntu 22.04 LTS atau Ubuntu 24.04 LTS (64-bit).
- **Spesifikasi Minimum:** 2 vCPU, 4 GB RAM, 30 GB SSD.
  > **Tips RAM 4 GB:** Proses kompilasi C++ TDLib pertama kali cukup berat di memori. Sangat disarankan menyiapkan **swap minimal 2–4 GB** sebelum build agar tidak terkena OOM (*Out of Memory*):
  > ```bash
  > sudo fallocate -l 4G /swapfile
  > sudo chmod 600 /swapfile
  > sudo mkswap /swapfile
  > sudo swapon /swapfile
  > echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
  > ```
- **Kredensial API Telegram:** Daftar/login di [https://my.telegram.org](https://my.telegram.org) → **API development tools** untuk mendapatkan `TELEGRAM_API_ID` dan `TELEGRAM_API_HASH`.
- **Domain (Direkomendasikan):** Arahkan DNS **A-record** domain/subdomain Anda (mis. `promo.domainanda.com`) ke IP publik VPS agar Caddy otomatis menerbitkan sertifikat HTTPS. *(Jika belum memiliki domain, lihat Opsi B pada Langkah 5).*

---

### 2. Install Docker Engine & Firewall (UFW)

Masuk ke VPS via SSH lalu jalankan:

```bash
# Update paket & install prasyarat
sudo apt-get update
sudo apt-get install -y ca-certificates curl git ufw

# Install Docker Engine + Docker Compose Plugin (resmi dari Docker)
curl -fsSL https://get.docker.com | sudo sh
sudo systemctl enable --now docker

# Verifikasi versi Docker & Compose v2
docker --version
docker compose version
```

Konfigurasi firewall UFW — buka **hanya** port SSH (`22`), HTTP (`80`), dan HTTPS (`443`). Jangan pernah membuka port PostgreSQL (`5432`) atau TDLib (`8000`) ke internet publik:

```bash
sudo ufw allow OpenSSH
sudo ufw allow 80/tcp
sudo ufw allow 443/tcp
sudo ufw enable
sudo ufw status
```

---

### 3. Clone Repository

```bash
sudo mkdir -p /opt/rajahemat-promo
cd /opt/rajahemat-promo
git clone https://github.com/kiboy19/TeleForwarder.git
cd TeleForwarder
```

---

### 4. Konfigurasi Environment (`.env`)

Salin template `.env.example` dan amankan permission file:

```bash
cp .env.example .env
chmod 600 .env
```

Generate nilai secret acak yang kuat:

```bash
echo "APP_KEY=base64:$(openssl rand -base64 32)"
echo "TDLIB_INTERNAL_TOKEN=$(openssl rand -hex 32)"
echo "TDLIB_WEBHOOK_SECRET=$(openssl rand -hex 32)"
echo "POSTGRES_PASSWORD=$(openssl rand -hex 24)"
```

Buka `.env` dengan editor (`nano .env`) lalu sesuaikan variabel berikut:

| Variabel | Contoh Nilai | Keterangan |
| --- | --- | --- |
| `APP_ENV` / `APP_DEBUG` | `production` / `false` | Wajib `production` dan `false` di VPS. |
| `APP_KEY` | `base64:...` | Kunci enkripsi Laravel (dipakai juga untuk mengenkripsi sesi TDLib — **wajib dibackup**). |
| `APP_DOMAIN` | `promo.domainanda.com` | Domain untuk sertifikat SSL Caddy. |
| `CADDY_EMAIL` | `owner@domainanda.com` | Email notifikasi Let's Encrypt. |
| `APP_URL` | `https://promo.domainanda.com` | URL utama aplikasi (pakai `http://<IP_VPS>` jika mode IP tanpa SSL). |
| `SESSION_SECURE_COOKIE` | `true` | Set `true` untuk HTTPS. **Wajib `false`** jika mengakses lewat `http://<IP_VPS>`. |
| `TELEGRAM_API_ID` | `12345678` | API ID dari `my.telegram.org`. |
| `TELEGRAM_API_HASH` | `abcdef123456...` | API Hash dari `my.telegram.org`. |
| `TDLIB_INTERNAL_TOKEN` | `(64 hex chars)` | Token autentikasi internal Laravel ↔ `tdlib-service`. |
| `TDLIB_WEBHOOK_SECRET` | `(64 hex chars)` | Secret HMAC-SHA256 untuk verifikasi webhook `tdlib-service` → Laravel. |
| `STORE_BOT_USERNAME` | `@rajahemat_bot` | Username bot toko sumber pesan promo. |
| `POSTGRES_PASSWORD` | `(48 hex chars)` | Password database PostgreSQL. |

Variabel opsional pacing (sudah memiliki nilai default aman di `docker-compose.yml`):
- `RAJAHEMAT_PACING_IMMEDIATE_MIN_SEC=3` & `RAJAHEMAT_PACING_IMMEDIATE_MAX_SEC=7` (jeda kirim langsung)
- `RAJAHEMAT_PACING_SCHEDULED_MIN_SEC=1` & `RAJAHEMAT_PACING_SCHEDULED_MAX_SEC=3` (jeda daftar pesan terjadwal)
- `RAJAHEMAT_JOIN_PACING_MIN_SEC=30` & `RAJAHEMAT_JOIN_PACING_MAX_SEC=60` (jeda join grup otomatis per akun)
- `RAJAHEMAT_JOIN_MAX_LINKS_PER_BATCH=30` (batas link per batch join)

---

### 5. Konfigurasi Mode Akses (Domain HTTPS vs IP HTTP)

#### Opsi A — Menggunakan Domain + HTTPS Otomatis (Direkomendasikan)
Tidak perlu mengubah `docker/caddy/Caddyfile`. Pastikan saja:
- DNS A-record `APP_DOMAIN` sudah mengarah ke IP VPS.
- Di `.env`:
  ```env
  APP_DOMAIN=promo.domainanda.com
  APP_URL=https://promo.domainanda.com
  SESSION_SECURE_COOKIE=true
  ```

#### Opsi B — Akses Langsung via IP Publik VPS (HTTP `:80`, Tanpa Domain)
Jika VPS belum memiliki domain dan ingin diakses langsung lewat `http://<IP_VPS>`:

1. Di `.env`, pastikan:
   ```env
   APP_URL=http://<IP_VPS>
   SESSION_SECURE_COOKIE=false
   ```
   *(Jika `SESSION_SECURE_COOKIE=true` di HTTP, login akan gagal dengan error **`419 Page Expired`**).*

2. Ganti isi `docker/caddy/Caddyfile` agar melayani HTTP `:80` tanpa auto-HTTPS:
   ```bash
   cat << 'EOF' > docker/caddy/Caddyfile
   {
   	auto_https off
   }

   :80 {
   	encode zstd gzip

   	@blocked {
   		path /internal /internal/* /index.php /index.php/*
   	}
   	respond @blocked 403

   	header {
   		X-Content-Type-Options "nosniff"
   		X-Frame-Options "DENY"
   		Referrer-Policy "no-referrer"
   		Permissions-Policy "camera=(), microphone=(), geolocation=()"
   		-Server
   	}

   	reverse_proxy web:80
   }
   EOF
   ```

---

### 6. Build Image TDLib & Jalankan Aplikasi

1. **Build base image TDLib (`libtdjson.so`) — cukup dijalankan SEKALI:**
   Proses ini mengkompilasi TDLib versi tersemat (*pinned commit*) dari source C++ dan biasanya memakan waktu **10–20 menit** tergantung jumlah core CPU VPS.
   ```bash
   docker build -f docker/tdlib-base/Dockerfile -t rajahemat-tdlib-base:pinned .
   ```

2. **Build seluruh image aplikasi:**
   ```bash
   docker compose build
   ```

3. **Jalankan PostgreSQL & lakukan migrasi database terlebih dahulu** (sebelum menyalakan `worker`/`scheduler`):
   ```bash
   docker compose up -d postgres
   docker compose run --rm web php artisan migrate --force
   ```

4. **Jalankan seluruh 6 container stack:**
   ```bash
   docker compose up -d
   ```

5. **Buat akun pemilik tunggal untuk login ke dashboard:**
   ```bash
   docker compose exec -it web php artisan rajahemat:create-owner owner@rajahemat.id
   ```
   Masukkan password yang kuat saat diminta. *(Aplikasi ini sengaja menonaktifkan registrasi publik `/register` demi keamanan).*

> **Catatan Operasional:** Jangan menjalankan `php artisan config:cache` secara manual di satu container saja karena `web`, `worker`, dan `scheduler` membaca variabel langsung dari environment `docker-compose.yml`.

---

### 7. Verifikasi Pasca-Deploy

Pastikan seluruh 6 container berjalan dan sehat (`Up` / `healthy`):

```bash
docker compose ps
```

Jika menggunakan **Opsi A (Domain HTTPS)**, jalankan smoke-test keamanan otomatis:

```bash
chmod +x scripts/verify_stage4_deployment.sh
./scripts/verify_stage4_deployment.sh promo.domainanda.com
```

Untuk memantau log real-time seluruh layanan:

```bash
docker compose logs -f --tail=100 web worker scheduler tdlib-service
```

Buka browser dan akses `https://promo.domainanda.com` (atau `http://<IP_VPS>`), lalu login menggunakan email & password pemilik yang baru saja dibuat.

---

## Panduan Penggunaan Aplikasi

### 1. Menghubungkan Akun Telegram
1. Masuk ke menu **Akun Telegram** (`/accounts`).
2. Tambahkan akun baru dengan mengisi label (mis. `Akun Promo 1`) lalu klik **Hubungkan**.
3. Masukkan nomor telepon internasional (`+628...`), kode OTP yang masuk ke aplikasi Telegram Anda, dan kata sandi 2FA (jika aktif) hingga status berubah menjadi **Siap (`ready`)**.
4. Pastikan **Bot Toko** (`@rajahemat_bot` atau sesuai `STORE_BOT_USERNAME`) sudah pernah di-`/start` oleh akun Telegram tersebut, lalu klik **Resolve Bot Toko** di kartu akun.

### 2. Join Grup Secara Massal (Opsional)
1. Buka menu **Join Grup** (`/group-joins`).
2. Tempel daftar link grup Telegram (1 link per baris, maks. 30 link per batch).
3. Centang satu atau beberapa akun yang ingin di-join-kan, lalu klik **Mulai Join Grup**.
4. Pantau progres tiap link secara berkala; worker otomatis memberi jeda `30–60 detik` per akun agar aman dari spam limit Telegram.

### 3. Menyimpan Grup, Tag & Menyalin Link Grup
1. Buka menu **Grup Tersimpan** (`/groups` → pilih akun).
2. Di panel kiri **Tambah dari Telegram**, cari nama grup lalu klik **Muat Grup** dan simpan grup (untuk grup forum, pilih topik yang diinginkan terlebih dahulu).
3. Buat **Tag** (mis. `LPM Pagi`, `LPM Utama`) dan tempelkan ke grup-grup terkait agar pengiriman lebih cepat.
4. Untuk memindahkan daftar grup ke akun Telegram lain:
   - Klik **Sinkronkan Link Telegram** untuk mengambil link grup secara otomatis.
   - Gunakan tombol **Salin Link** (satuan) atau **Salin Semua Link** (massal sesuai filter/tag), lalu tempelkan langsung ke halaman **Join Grup**.

### 4. Membuat Pengiriman Promo (Langsung & Jadwal Massal)
1. Buka menu **Buat Pengiriman** (`/dispatches/create`).
2. **Langkah 1:** Pilih akun pengirim yang berstatus **Siap**.
3. **Langkah 2:** Pilih pesan foto + caption dari daftar pesan bot toko dan cek preview-nya.
4. **Langkah 3:**
   - Pilih tujuan lewat **Tag**, **Grup Individual**, atau centang **Pilih Semua**. Daftar tujuan otomatis terdeduplikasi.
   - Pilih **Kirim Sekarang** atau **Jadwalkan (WIB)**.
   - Pada mode **Jadwalkan (WIB)**, klik **`+ Tambah Jadwal (+1 Jam)`** atau **`+ Besok (Jam Sama)`** jika ingin menjadwalkan beberapa waktu sekaligus (maks. 50 jadwal per submit).
5. **Langkah 4:** Periksa ringkasan jumlah grup, jumlah jadwal, dan total pengiriman, lalu klik **Konfirmasi**.

### 5. Memantau Jadwal & Riwayat
- **Menu Jadwal (`/schedules`):** Menampilkan semua pengiriman terjadwal aktif, lengkap dengan tombol batal per grup atau batal sisa target.
- **Menu Riwayat (`/dispatches`):** Menampilkan log kronologi tiap target grup, tombol **Periksa Ulang Telegram** & **Resolusi Manual** (untuk status `Perlu Dicek`), serta **Coba Ulang Target Gagal**.

---

## Update Aplikasi di VPS

Setiap kali ada pembaruan kode di GitHub (`main`):

```bash
cd /opt/rajahemat-promo/TeleForwarder

# Jika Anda memodifikasi docker/caddy/Caddyfile secara lokal (mis. mode IP HTTP),
# simpan sementara sebelum pull agar tidak bentrok:
# git stash push -m "local-caddyfile" docker/caddy/Caddyfile

git pull origin main

# Kembalikan Caddyfile lokal jika tadi di-stash:
# git stash pop

# Rebuild image yang berubah, jalankan migrasi jika ada, lalu restart container
docker compose build tdlib-service web worker scheduler
docker compose run --rm web php artisan migrate --force
docker compose up -d
```

> **Catatan:** Image `rajahemat-tdlib-base:pinned` **tidak perlu di-build ulang** saat update rutin (kecuali jika ada perubahan pada `docker/tdlib-base/Dockerfile`).

---

## Backup & Restore

### Backup Database PostgreSQL Harian
```bash
cd /opt/rajahemat-promo/TeleForwarder
docker compose exec -T postgres pg_dump -U "${POSTGRES_USER:-rajahemat}" "${POSTGRES_DB:-rajahemat_promo}" | gzip > "backup_pg_$(date +%F).sql.gz"
```

### Restore Database PostgreSQL
```bash
gunzip -c backup_pg_YYYY-MM-DD.sql.gz | docker compose exec -T postgres psql -U "${POSTGRES_USER:-rajahemat}" "${POSTGRES_DB:-rajahemat_promo}"
```

### Hal Kritis untuk Backup
1. **Simpan salinan file `.env` (terutama `APP_KEY`) secara offline.** Jika `APP_KEY` hilang, kolom `session_key_encrypted` di database tidak dapat didekripsi sehingga semua akun Telegram harus login ulang OTP/2FA.
2. **Volume `tdlib_sessions`** menyimpan database SQLite TDLib terenkripsi. Jika ingin memindahkan server VPS, hentikan container `tdlib-service` terlebih dahulu (`docker compose stop tdlib-service`) sebelum menyalin volume agar file SQLite tidak korup.

---

## Troubleshooting Umum

| Gejala / Error | Penyebab | Solusi |
| --- | --- | --- |
| **`419 Page Expired`** saat login di `http://<IP_VPS>` | `SESSION_SECURE_COOKIE=true` membuat browser menolak cookie session pada koneksi non-HTTPS. | Ubah `SESSION_SECURE_COOKIE=false` dan `APP_URL=http://<IP_VPS>` di `.env`, lalu jalankan `docker compose up -d --force-recreate web worker scheduler`. |
| **`SCHEDULE_TIME_PASSED`** pada sebagian grup saat jadwal terlalu mepet | Pendaftaran jadwal diproses berurutan (`1–3 detik` per grup). Jika mengirim ke 30 grup dengan jadwal hanya 2–3 menit lagi, grup terakhir bisa kehabisan waktu sebelum sempat didaftarkan ke Telegram. | Atur waktu jadwal minimal **5–10 menit** ke depan apabila target grup banyak (mis. 30+ grup). Untuk jadwal massal, sistem otomatis mengurutkan jadwal paling awal lebih dulu. |
| **`FLOOD_WAIT`** | Batas kecepatan sementara dari Telegram. | Tidak perlu tindakan manual; worker otomatis menunggu sampai masa cooldown selesai lalu melanjutkan antrean. |
| **`PEER_FLOOD` / `USER_RESTRICTED`** | Pembatasan spam dari Telegram pada akun terkait. | Antrean akun otomatis dijeda untuk mencegah blokir permanen. Cek `@SpamBot` di Telegram, lalu klik **Lanjutkan Antrean** atau **Batalkan Antrean Tertunda** di menu **Akun Telegram**. |
| **`SESSION_REVOKED`** | Sesi akun dicabut dari perangkat Telegram lain. | Buka `/accounts`, klik **Login Ulang** (OTP/2FA), lalu lanjutkan/batalkan antrean tertunda. |
| **Target berstatus `Perlu Dicek`** | Timeout jaringan saat forward atau bukti terbit belum ditemukan di 50 pesan terakhir. | Buka detail riwayat lalu klik **Periksa Ulang Telegram** (mengecek 100 pesan terakhir). Jika perlu, cek grup langsung lalu isi **Resolusi Manual**. |
| **Grup privat tidak muncul link setelah sinkronisasi** | Telegram tidak membagikan *invite link* grup privat kepada member non-admin. | Isi manual link undangan pada kolom **Link Grup Telegram (Opsional)** di kartu grup tersimpan, atau join grup tersebut melalui fitur **Join Grup** agar link otomatis tersimpan. |

---

## Pengembangan Lokal & Testing

### 1. Laravel Web (`apps/web`)
Prasyarat: PHP 8.4+, Composer, Node.js 20+.

```bash
cd apps/web
composer install
npm install
npm run build
php artisan test
```

### 2. TDLib Service (`services/tdlib-service`)
Prasyarat: Python 3.12+.

```bash
cd services/tdlib-service
python -m venv .venv
# Linux/macOS: source .venv/bin/activate
# Windows PowerShell: .\.venv\Scripts\Activate.ps1
pip install -r requirements.txt
pytest tests -q
```

---

## Referensi Dokumentasi Internal

- Runbook deploy & rilis terbatas: [`docs/runbooks/vps-deploy-and-limited-release.md`](docs/runbooks/vps-deploy-and-limited-release.md)
- Desain sistem utama: [`docs/superpowers/specs/2026-12-01-rajahemat-forward-promo-design.md`](docs/superpowers/specs/2026-12-01-rajahemat-forward-promo-design.md)
- Desain fitur join grup otomatis: [`docs/superpowers/specs/2026-12-02-group-join-by-link-design.md`](docs/superpowers/specs/2026-12-02-group-join-by-link-design.md)
