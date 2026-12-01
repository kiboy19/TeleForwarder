# Runbook Deploy VPS & Rilis Terbatas — Rajahemat Forward Promo (V1)

> **Target:** 1 VPS Linux (Ubuntu 22.04/24.04 LTS, minimal 2 vCPU / 4 GB RAM / 30 GB SSD) dengan Docker Engine + Docker Compose v2.

---

## 1. Prasyarat Infrastruktur & Firewall

1. **DNS:** Arahkan DNS A-record `APP_DOMAIN` (mis. `promo.rajahemat.id`) ke IP publik VPS.
2. **Firewall (UFW):** Buka **hanya** SSH (`22/tcp`), HTTP (`80/tcp` untuk ACME/redirect Caddy), dan HTTPS (`443/tcp`). **Jangan** membuka port `5432` (PostgreSQL), `8000` (`tdlib-service`), atau port container Laravel langsung ke publik.
   ```bash
   sudo ufw allow OpenSSH
   sudo ufw allow 80/tcp
   sudo ufw allow 443/tcp
   sudo ufw enable
   ```
3. **Kredensial Telegram:** Dapatkan `TELEGRAM_API_ID` dan `TELEGRAM_API_HASH` dari [https://my.telegram.org](https://my.telegram.org).

---

## 2. Konfigurasi `.env` & Secret (Permission `600`)

Di direktori repository di VPS:

```bash
cp .env.example .env
chmod 600 .env
```

Buat secret acak yang kuat untuk semua token/password:

```bash
echo "APP_KEY=base64:$(openssl rand -base64 32)"
echo "TDLIB_INTERNAL_TOKEN=$(openssl rand -hex 32)"
echo "TDLIB_WEBHOOK_SECRET=$(openssl rand -hex 32)"
echo "POSTGRES_PASSWORD=$(openssl rand -hex 24)"
```

Pastikan nilai berikut terisi di `.env`:
- `APP_ENV=production` dan `APP_DEBUG=false`
- `APP_DOMAIN=promo.rajahemat.id` dan `APP_URL=https://promo.rajahemat.id`
- `CADDY_EMAIL=email-pemilik@domain.com`
- `SESSION_SECURE_COOKIE=true`
- `LOG_CHANNEL=stderr`
- `DB_QUEUE_RETRY_AFTER=120`
- `TELEGRAM_API_ID` & `TELEGRAM_API_HASH`
- `STORE_BOT_USERNAME=@rajahemat_bot` (atau username bot toko aktual)

---

## 3. Build Image & Boot Pertama Kali

1. **Build base image TDLib pinned** (hanya perlu sekali atau saat upgrade commit TDLib; memakan waktu ~10–20 menit karena kompilasi C++ `libtdjson.so`):
   ```bash
   docker build -f docker/tdlib-base/Dockerfile -t rajahemat-tdlib-base:pinned .
   ```
2. **Build image aplikasi, nyalakan PostgreSQL, dan jalankan migrasi SEBELUM menyalakan `worker`/`scheduler`:**
   ```bash
   docker compose build
   docker compose up -d postgres
   docker compose run --rm web php artisan migrate --force
   ```
3. **Jalankan seluruh stack & buat akun pemilik tunggal (1 kali):**
   ```bash
   docker compose up -d
   docker compose exec -it web php artisan rajahemat:create-owner owner@rajahemat.id
   ```
   > **Catatan:** Jangan menjalankan `config:cache` secara manual di dalam satu container saja karena `web`, `worker`, dan `scheduler` tidak berbagi `bootstrap/cache`; seluruh konfigurasi dibaca langsung dari environment variables di `docker-compose.yml` sehingga perubahan `.env` langsung berlaku saat `docker compose up -d`.

---

## 4. Verifikasi Pasca-Deploy (Wajib Sebelum Rilis Terbatas)

1. **Jalankan smoke-test edge & keamanan:**
   ```bash
   chmod +x scripts/verify_stage4_deployment.sh
   ./scripts/verify_stage4_deployment.sh promo.rajahemat.id
   ```
   Semua pemeriksaan **harus `[PASS]`**, terutama:
   - `http://...` redirect 301/308 ke `https://...`
   - `POST https://.../internal/tdlib/events` mengembalikan **HTTP `403`**
   - `GET https://.../register` mengembalikan **HTTP `404`**
   - Header keamanan (`Strict-Transport-Security`, `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `X-Request-Id`) aktif
   - Seluruh 6 container (`postgres`, `tdlib-service`, `web`, `worker`, `scheduler`, `caddy`) berstatus `running`
   - Nihil kebocoran token/API hash pada `docker compose logs`

2. **Uji live TDLib (Tahap 1 Gate) pada 1 akun uji + 2 grup uji (1 grup biasa + 1 grup forum bertopik):**
   - Verifikasi native forward (foto + caption + atribusi forward identik dengan forward manual).
   - Verifikasi pesan terjadwal 3 menit ke depan terbit meski browser ditutup.
   - Verifikasi pembatalan pesan terjadwal berhasil menghapus pesan dari antrean Telegram.

---

## 5. Checklist Rilis Terbatas (Rollout Bertahap)

1. **Hari 1 (Uji Terbatas):**
   - Hubungkan **1 akun Telegram** terlebih dahulu lewat menu **Akun** (`/accounts`).
   - Daftarkan **2–3 grup LPM uji** (minimal 1 grup forum bertopik) dan beri tag `uji-terbatas`.
   - Lakukan 1 pengiriman mode **Kirim Sekarang** dan 1 pengiriman mode **Jadwalkan (WIB)**.
   - Pantau halaman **Riwayat** (`/dispatches`) dan `docker compose logs -f worker scheduler tdlib-service`.
2. **Hari 2–3 (Ekspansi Terkendali):**
   - Tambahkan akun ke-2 secara paralel; pastikan kartu akun & daftar grup terisolasi per akun.
   - Mulai tambahkan grup LPM produksi dalam kelompok 10–15 grup dengan pacing default (`3–7 detik` immediate, `1–3 detik` scheduled).
   - Pastikan tidak ada lonjakan `FLOOD_WAIT` atau `Perlu Dicek`.

---

## 6. Backup & Restore

- **Backup PostgreSQL harian** (termasuk `telegram_accounts.session_key_encrypted`, `saved_groups`, `dispatches`, `dispatch_targets`, `dispatch_events`):
  ```bash
  docker compose exec -T postgres pg_dump -U "${POSTGRES_USER:-rajahemat}" "${POSTGRES_DB:-rajahemat_promo}" | gzip > "backup_pg_$(date +%F).sql.gz"
  ```
- **Catatan penting tentang `APP_KEY`:** Simpan salinan `.env` (khususnya `APP_KEY`) secara aman di password manager offline. Jika `APP_KEY` hilang, `session_key_encrypted` tidak dapat didekripsi dan akun harus login ulang OTP/2FA.
- **Volume `tdlib_sessions`:** Berisi database TDLib terenkripsi per `account_uuid`. Jika memindahkan VPS, hentikan `tdlib-service` terlebih dahulu sebelum mengarsipkan volume `tdlib_sessions` agar SQLite TDLib tidak korup.

---

## 7. Playbook Penanganan Insiden

| Kejadian | Gejala di Dashboard | Tindakan Pemilik |
| --- | --- | --- |
| **`FLOOD_WAIT`** | Akun menampilkan `Cooldown s.d. HH:mm WIB`, target kembali `Menunggu`. | **Tidak perlu tindakan manual** — worker otomatis melanjutkan setelah cooldown berakhir. Pertimbangkan memperpanjang `RAJAHEMAT_PACING_IMMEDIATE_MIN_SEC` jika sering terjadi. |
| **`PEER_FLOOD` / `USER_RESTRICTED`** | Akun berstatus `Dijeda: PeerFlood`, sisa target `Menunggu` dibekukan. | Cek akun `@SpamBot` di aplikasi Telegram. Setelah pulih, buka `/accounts` dan pilih **Lanjutkan Antrean** atau **Batalkan Antrean Tertunda**. |
| **`SESSION_REVOKED`** | Akun berstatus `Sesi Dicabut`, antrean dibekukan; akun lain tetap jalan normal. | Buka `/accounts`, klik **Login Ulang** (OTP/2FA), lalu pilih **Lanjutkan Antrean** atau **Batalkan Antrean Tertunda**. |
| **Target `Perlu Dicek` (`needs_check`)** | Muncul saat timeout jaringan atau bukti terbit tidak ditemukan di 50 pesan terakhir. | Klik **Periksa Ulang Telegram** (cek 100 pesan terakhir). Jika masih `Perlu Dicek`, cek grup langsung di Telegram lalu isi **Resolusi Manual** (`Terkirim` / `Gagal` / `Dibatalkan`). Hanya target berstatus `Gagal` yang dapat di-retry via **Coba Ulang Target Gagal**. |
| **Container restart / VPS sempat offline** | Scheduler `rajahemat:sync-tdlib-clients` (1m) dan `rajahemat:reconcile-targets` (2m) berjalan otomatis. | Tunggu 2–3 menit setelah VPS menyala; cek `docker compose ps` dan halaman **Riwayat** untuk memastikan seluruh jadwal terlewat telah direkonsiliasi. |
