# Dokumen Perencanaan Final: Aplikasi Forward Promo Telegram Rajahemat (V1)

> **Status:** Draft Final untuk Review & Persetujuan Pemilik  
> **Tanggal:** 2026-12-01  
> **Dokumen Sumber:** `docs/Perencanaan-Aplikasi-Forward-Promo-Rajahemat.md`  
> **Cakupan:** Versi 1 (MVP siap produksi terbatas) + Roadmap Fase 2  
> **Pendekatan Arsitektur Dipilih:** Pendekatan 1 — Laravel + Blade + Layanan Internal Python (`FastAPI` + TDLib `libtdjson`) + PostgreSQL + Docker Compose

---

## 1. Latar Belakang, Tujuan (*Intent & Why*), dan Skala Proyek

### 1.1 Masalah yang Diselesaikan
Rajahemat sudah mengoperasikan bot toko Telegram untuk melakukan broadcast foto dan teks promosi ke pelanggan. Untuk memperluas jangkauan ke grup jual beli dan Lapak Promote (LPM), pemilik toko saat ini mengambil pesan broadcast dari chat bot toko di akun Telegram pribadinya, lalu meneruskannya (*forward*) secara manual satu per satu ke puluhan grup target. Proses ini berulang untuk setiap promo, setiap akun pengirim, dan setiap grup tujuan—rawan terlewat, memakan waktu, dan tidak bisa berjalan saat pemilik sedang offline.

### 1.2 Tujuan Produk
Membangun satu **dashboard privat** bagi pemilik Rajahemat untuk mengotomatisasi tahap pasca-broadcast menggunakan **sesi akun Telegram pribadi** (bukan bot pengirim):
1. Memilih akun Telegram pribadi sebagai pengirim.
2. Mengambil pesan promo (foto + caption) langsung dari chat bot toko pada akun tersebut beserta preview-nya.
3. Meneruskan (*native forward*) ke satu grup, beberapa grup, atau kumpulan grup bertag (termasuk topik spesifik pada grup forum) tanpa duplikasi.
4. Menjalankan pengiriman saat itu juga atau menjadwalkan sekali kirim dalam WIB dengan memanfaatkan antrean pesan terjadwal resmi Telegram.
5. Membatalkan jadwal sebelum terkirim serta memantau riwayat dan status akurat untuk setiap grup tujuan.

### 1.3 Skala Proyek
Proyek penuh (*full project*) yang dibangun secara bertahap dalam 4 milestone verifikasi, dengan disiplin ruang lingkup V1 agar cepat terbukti aman pada grup LPM nyata sebelum melangkah ke fitur lanjutan.

---

## 2. Goals, Non-Goals, dan Anti-Goals

### 2.1 Goals (Kriteria Keberhasilan V1)
- **Isolasi multi-akun:** Pemilik dapat menghubungkan beberapa akun Telegram pribadi; gangguan sesi atau pembatasan pada Akun A tidak mengganggu Akun B.
- **Manajemen tujuan akurat:** Setiap akun memiliki daftar grup, topik forum (opsional), tag, catatan aturan posting, dan status aktif/nonaktif sendiri. Penggabungan beberapa tag otomatis terdeduplikasi.
- **Keutuhan pesan promo:** Menggunakan *native forward* TDLib (`send_copy = false`) sehingga gambar, caption, format teks, dan atribusi forward identik dengan forward manual.
- **Penjadwalan tahan offline:** Pesan terjadwal didaftarkan ke server Telegram (input WIB, disimpan UTC) sehingga tetap berjalan meski VPS/dashboard sedang offline, dan dapat dibatalkan per tujuan atau sekaligus.
- **Transparansi status per tujuan:** Setiap grup tujuan memiliki riwayat status yang jelas (`Menunggu`, `Diproses`, `Terjadwal`, `Terkirim`, `Gagal`, `Perlu Dicek`, `Dibatalkan`) dan percobaan ulang manual hanya untuk target yang dipastikan `Gagal`.

### 2.2 Non-Goals (Di Luar Cakupan V1 — Masuk Roadmap Fase 2)
- Mengirim dari beberapa akun pengirim dalam satu layar pengiriman sekaligus.
- Dukungan album (*media group*), video, dokumen, stiker, atau pesan teks tanpa foto.
- Template pengiriman dan jadwal berulang (*recurring schedule*).
- Analitik performa promosi, pelaporan lintas kampanye, dan integrasi draft langsung dengan sistem/database bot toko.
- Multi-user dashboard / sistem role dan izin banyak admin.

### 2.3 Anti-Goals (Kegagalan Fatal Meski Aplikasi Secara Teknis Berjalan)
- **Pengiriman ganda (*double-send*):** Satu pengiriman meneruskan pesan dua kali ke grup/topik yang sama akibat klik konfirmasi berulang, tag tumpang tindih, atau retry worker otomatis saat status tidak pasti.
- **Klaim palsu `Terkirim`:** Menandai pesan terjadwal sebagai `Terkirim` hanya karena pesan hilang dari antrean terjadwal tanpa bukti dari Telegram.
- **Pemblokiran massal akun pribadi:** Mengirim forward secara paralel/burst ke banyak grup dari satu akun tanpa *pacing* dan tanpa menghormati `FLOOD_WAIT`/`PEER_FLOOD`.
- **Kebocoran rahasia & privasi:** Tercatatnya OTP, kata sandi 2FA Telegram, kunci enkripsi sesi, atau tampilnya percakapan pribadi selain chat bot toko di dashboard.

---

## 3. Pendekatan Arsitektur yang Dipertimbangkan & Keputusan Final

| Pendekatan | Ringkasan | Trade-off | Keputusan |
| --- | --- | --- | --- |
| **Pendekatan 1: Laravel + Blade + Layanan Internal Python (`FastAPI` + TDLib `libtdjson`)** | Laravel menangani dashboard, auth, PostgreSQL, dan Queue. Container internal Python/FastAPI menjalankan daemon `libtdjson` multi-klien dengan DB sesi terenkripsi per akun, diakses via HTTP internal dan mengirim update lewat webhook bertanda tangan HMAC. | Dua bahasa di satu repo (PHP + Python) dan perlu memisahkan *base Docker image* untuk kompilasi `libtdjson` sekali pakai. | **DIPILIH** — 100% selaras dengan dokumen awal, enkripsi sesi bawaan TDLib, sinkronisasi update offline lebih kuat, dan wrapper Python paling ringkas dirawat. |
| **Pendekatan 2: Laravel + Blade + Layanan Internal Node.js (`Fastify` + `tdl` + `prebuilt-tdlib`)** | Pola komunikasi sama (HTTP internal + webhook HMAC), menggunakan wrapper TypeScript dan binary `prebuilt-tdlib`. | Bergantung pada rilis binary pihak ketiga (`prebuilt-tdlib`) untuk fitur terbaru Telegram; footprint RAM sedikit lebih tinggi. | Ditolak — ketergantungan binary pihak ketiga berisiko saat perlu mengunci/menyesuaikan versi TDLib untuk forum topic & jadwal. |
| **Pendekatan 3: Laravel + Blade + Layanan Internal Python MTProto Murni (`Telethon`)** | Mengganti TDLib dengan library MTProto Python murni tanpa kompilasi C++. | Menyimpang dari keputusan TDLib; sesi SQLite tidak punya enkripsi lokal bawaan seketat TDLib dan manajemen sinkronisasi offline lebih manual. | Ditolak — pengguna memilih tetap konsisten menggunakan TDLib sesuai dokumen perencanaan awal. |

---

## 4. Batasan Global (*Constraints*) & Keputusan Rancangan Default

### 4.1 Batasan Teknis & Operasional
- **Single-owner private dashboard:** Hanya satu pemilik yang mengakses aplikasi melalui HTTPS.
- **Tipe ID 64-bit:** Semua ID Telegram (`telegram_user_id`, `chat_id`, `topic_id`/`message_thread_id`, `message_id`) wajib disimpan sebagai integer 64-bit (`BIGINT` di PostgreSQL).
- **Standar Waktu:** Semua waktu di database dan komunikasi antar-layanan disimpan dalam **UTC** (`TIMESTAMPTZ` / Unix timestamp). Input dan tampilan di dashboard menggunakan **WIB (`Asia/Jakarta`)**.
- **Batas Penjadwalan Telegram:**
  - Minimal **2 menit** di masa depan saat konfirmasi (mencegah jadwal kadaluarsa sebelum worker mendaftarkannya).
  - Maksimal **365 hari** di masa depan (batas resmi Telegram).
  - Maksimal **100 pesan terjadwal per chat** (batas resmi Telegram; error `SCHEDULE_TOO_MUCH` ditangani sebagai `Gagal` yang informatif).
- **Satu Sumber Foto+Caption per Pengiriman:** Pada V1, daftar pesan dari chat bot toko hanya menampilkan pesan yang memiliki foto (dengan atau tanpa caption teks; caption opsional boleh kosong, atau foto+caption). Pesan tanpa foto tidak bisa dipilih pada V1.

### 4.2 Keputusan Rancangan Default (*Design Calls*)
Keputusan berikut ditetapkan untuk menjaga kesederhanaan V1 dan dapat diubah jika pemilik menghendaki:
1. **Autentikasi Dashboard:** Login privat email + password bawaan Laravel (tanpa halaman registrasi publik, pembuatan akun owner melalui perintah CLI `php artisan rajahemat:create-owner`), *rate-limited* 5 percobaan/menit per IP, dan arsitektur siap ditambah TOTP 2FA bila diperlukan.
2. **Frontend Stack:** Laravel **Blade + Tailwind CSS + Alpine.js ringan** (tanpa SPA React/Vue) agar ringan, cepat dibangun, dan mudah dirawat dalam satu codebase Laravel.
3. **Reverse Proxy HTTPS:** **Caddy** dalam Docker Compose untuk terminasi TLS otomatis (Let's Encrypt) di depan container Laravel.
4. **Konfigurasi Bot Toko:** Memiliki nilai default global `STORE_BOT_USERNAME` di konfigurasi aplikasi (mis. `@rajahemat_bot`), namun dapat di-*override* per akun Telegram di halaman Akun jika diperlukan.
5. **Masa Simpan Cache Preview Foto:** Foto preview yang diunduh sementara ke penyimpanan privat Laravel kedaluwarsa otomatis setelah **24 jam** untuk preview pemilihan pesan dan **7 hari** untuk thumbnail riwayat pengiriman (konfigurabel lewat environment variable).
6. **Pacing Anti-Ban Default:** Eksekusi **1 target aktif pada satu waktu per akun Telegram** (serial per akun, paralel antar-akun) dengan jeda acak **3–7 detik** untuk kirim langsung dan **1–3 detik** untuk pendaftaran jadwal (konfigurabel lewat environment variable).
7. **Jalur Keluar Status `Perlu Dicek`:** Target `Perlu Dicek` tidak di-*retry* otomatis oleh worker. Pada halaman detail riwayat, pemilik mendapat dua aksi: **Periksa Ulang Telegram** (menjalankan `/reconcile` on-demand dengan jendela riwayat 100 pesan) dan **Resolusi Manual** setelah mengecek grup di Telegram (`Tandai Terkirim`, `Tandai Dibatalkan`, atau `Tandai Gagal`—tercatat sebagai event audit `owner_resolved`; status `Gagal` otomatis membuka tombol *Coba Ulang Target Gagal* sesuai UR-09).
8. **Penghentian `Kirim Sekarang` & Target `Menunggu` Pasca-Gangguan Akun:** Pengiriman mode `Kirim Sekarang` dapat dibatalkan kapan saja untuk sisa target yang masih berstatus `Menunggu` langsung dari halaman detail riwayat (`/dispatches/{id}`). Jika akun berhenti karena `PEER_FLOOD`, `SESSION_REVOKED`, atau `Putuskan Sementara`, sisa target `Menunggu` dibekukan (tidak pernah dikirim diam-diam berjam-jam kemudian). Saat akun pulih/login ulang, pemilik diminta memilih secara eksplisit: **Lanjutkan sisa target tertunda** atau **Batalkan semua target tertunda**.
9. **Pemisahan Aksi Akun & Arsip Akun:** Halaman Akun memisahkan **Putuskan Sementara** (`/disconnect`: status `disconnected`, dikecualikan dari *auto-reconnect* scheduler, berkas sesi tetap disimpan agar bisa disambungkan kembali tanpa OTP) dari **Logout & Hapus Sesi** (`/logout`: keluar dari Telegram dan menghapus folder sesi sehingga perlu OTP/2FA ulang). Akun yang tidak dipakai lagi memakai **Arsipkan** (`archived_at` soft-delete) agar seluruh riwayat pengiriman tetap utuh.

---

## 5. Arsitektur Sistem & Topologi Deployment

### 5.1 Diagram Arsitektur Komponen

```mermaid
flowchart LR
    Owner["Pemilik Rajahemat (Browser)"] -->|HTTPS :443| Caddy["Caddy Reverse Proxy"]
    Caddy -->|HTTP internal| Web["Laravel Web (Blade + API Internal)"]
    Web <-->|SQL + Locking| DB[("PostgreSQL 16")]
    Worker["Laravel Queue Worker (database driver)"] <-->|Atomic Claim + Jobs| DB
    Scheduler["Laravel Scheduler (Cron 1m)"] <-->|Reconcile + Cleanup| DB
    Web -->|HTTP + X-Internal-Token| TD["tdlib-service (Python FastAPI + libtdjson)"]
    Worker -->|HTTP + X-Internal-Token| TD
    Scheduler -->|HTTP + X-Internal-Token| TD
    TD -->|Webhook HMAC-SHA256| Web
    TD <-->|MTProto + Encrypted Local DB| TG(("Telegram Servers"))
```

### 5.2 Topologi Docker Compose (VPS)
Enam service dalam satu `docker-compose.yml`:
1. **`caddy`**: Reverse proxy HTTPS publik (`80`, `443`). Hanya terhubung ke `edge_net`.
2. **`web`**: Laravel + PHP-FPM (+ Nginx internal atau FrankenPHP). Terhubung ke `edge_net` dan `internal_net`. Melayani dashboard Blade dan endpoint webhook internal `/internal/tdlib/events` (diblokir di level Caddy agar **tidak pernah bisa diakses dari internet publik**).
3. **`worker`**: Menjalankan `php artisan queue:work database --tries=1 --timeout=90` pada `internal_net`. (Catatan: retry bisnis seperti `FLOOD_WAIT` dikelola eksplisit oleh logic aplikasi, bukan retry membabi buta dari queue, untuk mencegah *double-send*.)
4. **`scheduler`**: Menjalankan `php artisan schedule:work` pada `internal_net` untuk:
   - Rekonsiliasi target `processing` macet (> 2 menit) dan target `scheduled` yang melewati waktu kirim (tiap 2 menit).
   - Pembersihan cache file preview yang sudah melewati TTL (tiap 1 jam).
   - Pemeriksaan status koneksi/bootstrap klien TDLib bila `tdlib-service` baru saja restart (tiap 1 menit) — **hanya** menyambungkan ulang akun dengan `auth_status = ready` dan `archived_at IS NULL` (mengabaikan akun yang sengaja di-`disconnected`).
5. **`postgres`**: PostgreSQL 16 pada `internal_net` tanpa port publik ke host.
6. **`tdlib-service`**: Container Python FastAPI (`uvicorn --workers 1`, wajib 1 proses agar pool klien TDLib tersentralisasi di memori) membungkus `libtdjson.so`, terhubung ke `internal_net` dan akses keluar ke server Telegram (tanpa port masuk publik).

### 5.3 Strategi Build Docker `libtdjson`
Kompilasi TDLib dari source C++ memakan waktu lama dan RAM tinggi jika digabung dengan build harian aplikasi. Maka Docker build dipisah menjadi dua lapis:
- **`docker/tdlib-base/Dockerfile`**: Mengompilasi `libtdjson.so` dari commit/tag TDLib yang dikunci (diverifikasi saat Tahap 1) dalam *multi-stage build* dan menghasilkan base image minimal berisi `libtdjson.so` + runtime shared libraries. Base image ini cukup di-build sekali atau disimpan di registry privat.
- **`docker/tdlib-service/Dockerfile`**: Menggunakan `FROM rajahemat-tdlib-base:<pinned-version>`, lalu hanya menyalin kode Python FastAPI dan dependensinya sehingga rebuild rutin hanya butuh beberapa detik.

### 5.4 Volume Persisten
- `pg_data`: Data PostgreSQL.
- `tdlib_sessions`: Menyimpan direktori terpisah per akun (`/data/sessions/{account_uuid}/db` dan `/data/sessions/{account_uuid}/files`).
- `laravel_private_storage`: Menyimpan cache preview sementara (`storage/app/private/previews`).
- `caddy_data` & `caddy_config`: Sertifikat TLS Let's Encrypt.

---

## 6. Model Data & Skema PostgreSQL

### 6.1 Diagram Entitas

```mermaid
erDiagram
    users {
        bigint id PK
        varchar email UK
        varchar password
    }
    telegram_accounts {
        uuid id PK
        varchar label
        bigint telegram_user_id UK
        varchar auth_status
        bigint store_bot_chat_id
        text session_key_encrypted
        timestamptz cooldown_until
        boolean is_queue_paused
        varchar pause_reason
        timestamptz archived_at
    }
    saved_groups {
        bigint id PK
        uuid telegram_account_id FK
        bigint chat_id
        bigint topic_id
        varchar chat_title
        varchar topic_title
        boolean is_forum
        boolean is_active
        text posting_rules_note
    }
    tags {
        bigint id PK
        uuid telegram_account_id FK
        varchar name
    }
    saved_group_tag {
        bigint saved_group_id FK
        bigint tag_id FK
    }
    dispatches {
        bigint id PK
        uuid idempotency_key UK
        uuid telegram_account_id FK
        bigint parent_dispatch_id FK
        bigint source_chat_id
        bigint source_message_id
        varchar mode
        timestamptz scheduled_for_utc
        timestamptz confirmed_at
    }
    dispatch_targets {
        bigint id PK
        bigint dispatch_id FK
        bigint saved_group_id FK
        bigint chat_id
        bigint topic_id
        varchar status
        bigint temp_telegram_message_id
        bigint scheduled_message_id
        bigint sent_message_id
        varchar error_code
    }
    dispatch_events {
        bigint id PK
        bigint dispatch_target_id FK
        varchar event_type
        varchar from_status
        varchar to_status
        varchar external_ref
        jsonb payload_sanitized
        timestamptz created_at
    }

    telegram_accounts ||--o{ saved_groups : owns
    telegram_accounts ||--o{ tags : owns
    saved_groups }o--o{ tags : tagged_via
    telegram_accounts ||--o{ dispatches : sends
    dispatches ||--o{ dispatch_targets : contains
    dispatches ||--o{ dispatches : retries
    saved_groups ||--o{ dispatch_targets : snapshots
    dispatch_targets ||--o{ dispatch_events : logs
```

### 6.2 Aturan Skema & Constraint Penting
1. **Keunikan Grup Tersimpan (termasuk tanpa topik):**
   - `saved_groups` menggunakan unique index ekspresi:
     `CREATE UNIQUE INDEX uq_saved_groups_account_chat_topic ON saved_groups (telegram_account_id, chat_id, COALESCE(topic_id, 0));`
   - Catatan: Di PostgreSQL, `NULL != NULL` pada unique constraint biasa. `COALESCE(topic_id, 0)` memastikan satu grup tanpa topik (`topic_id IS NULL`) tidak bisa disimpan ganda.
2. **Keunikan Target dalam Satu Pengiriman (FR-02 & FR-04):**
   - `dispatch_targets` menggunakan unique index ekspresi:
     `CREATE UNIQUE INDEX uq_dispatch_targets_dispatch_chat_topic ON dispatch_targets (dispatch_id, chat_id, COALESCE(topic_id, 0));`
   - Menjamin pada level database bahwa tumpang tindih tag atau bug UI tidak pernah menghasilkan dua pekerjaan untuk tujuan yang sama dalam satu pengiriman.
   - `target_name_snapshot` dan `topic_name_snapshot` disimpan saat konfirmasi agar riwayat tetap terbaca meski nama grup berubah atau grup dihapus/dinonaktifkan kemudian. `saved_group_id` memakai `ON DELETE SET NULL`.
3. **Tag Per Akun:**
   - `tags` memiliki `CREATE UNIQUE INDEX uq_tags_account_name ON tags (telegram_account_id, LOWER(name));` sehingga tag Akun A tidak tercampur dengan Akun B.
4. **Idempotensi Konfirmasi Pengiriman:**
   - Form konfirmasi pengiriman membawa `idempotency_key` (UUID v4 yang dibuat saat layar ringkasan dirender).
   - `dispatches.idempotency_key` bersifat `UNIQUE`. Jika pemilik menekan tombol konfirmasi dua kali atau terjadi timeout jaringan lalu submit ulang, server mendeteksi kunci yang sama dan langsung mengarahkan ke detail pengiriman yang sudah ada tanpa membuat duplikat.
5. **Indeks Operasional Utama:**
   - `dispatch_targets (status, next_retry_at)` untuk pengambilan pekerjaan oleh worker.
   - `dispatch_targets (status, dispatch_id)` dan `dispatches (telegram_account_id, confirmed_at DESC)` untuk halaman Jadwal & Riwayat.
   - `dispatch_targets (chat_id, scheduled_message_id)` dan `dispatch_targets (chat_id, temp_telegram_message_id)` untuk pencocokan cepat webhook event dari TDLib.

---

## 7. Kontrak Layanan Internal TDLib (`tdlib-service`)

### 7.1 Manajemen Klien & Siklus Hidup
- `tdlib-service` berjalan sebagai satu proses async Python (`FastAPI` + `uvicorn --workers 1`).
- Menggunakan satu *background receiver thread* yang memanggil `td_receive(1.0)` terus-menerus dan meneruskan JSON update ke handler `asyncio` berdasarkan `client_id`.
- Setiap akun Telegram terhubung dipetakan 1-ke-1 ke `client_id` dan direktori disk `/data/sessions/{account_id}/`.
- **Pemulihan saat `tdlib-service` restart:** Kunci enkripsi database TDLib **tidak** disimpan di filesystem `tdlib-service`. Saat `tdlib-service` mulai ulang (atau saat Laravel Scheduler mendeteksi akun dengan `auth_status = ready` dan `archived_at IS NULL` belum terhubung di memori `tdlib-service` melalui `GET /health`), Laravel secara otomatis memanggil `POST /accounts/{account_id}/connect` dengan mengirimkan `database_encryption_key` yang baru didekripsi di memori untuk membangunkan kembali klien yang sudah terotorisasi. Akun dengan `auth_status = disconnected` (diputus sementara oleh pemilik) tidak pernah di-*auto-reconnect*.

### 7.2 Keamanan Komunikasi Antar-Layanan
- **Laravel -> `tdlib-service`**: Wajib menyertakan header `X-Internal-Token` (dibandingkan dengan `hmac.compare_digest`).
- **`tdlib-service` -> Laravel (`POST /internal/tdlib/events`)**: Wajib menyertakan `X-Timestamp` (Unix seconds) dan `X-Signature-256` (`HMAC-SHA256(webhook_secret, f"{timestamp}.{raw_body}")`). Laravel menolak request dengan selisih waktu > 60 detik atau tanda tangan tidak valid.

### 7.3 Daftar Endpoint HTTP Internal `tdlib-service`

| Method & Path | Fungsi | Input Utama | Output Utama / Catatan |
| --- | --- | --- | --- |
| `GET /health` | Status layanan & daftar klien aktif di memori | — | `{status: "ok", active_accounts: [{account_id, auth_status}]}` |
| `POST /accounts/{id}/connect` | Inisialisasi/buka klien TDLib per akun | `{encryption_key_b64}` (API ID & Hash dari env `tdlib-service`) | `{auth_status, telegram_user_id?, username?}` |
| `POST /accounts/{id}/auth/phone` | Mulai login akun Telegram | `{phone_number}` | `{auth_status}` (`awaiting_code`) — nomor HP tidak dicatat penuh di log |
| `POST /accounts/{id}/auth/code` | Verifikasi OTP Telegram | `{code}` | `{auth_status}` (`awaiting_password` atau `ready`) — **OTP dilarang masuk log** |
| `POST /accounts/{id}/auth/password` | Verifikasi 2FA Telegram | `{password}` | `{auth_status}` (`ready`) — **password dilarang masuk log** |
| `POST /accounts/{id}/disconnect` | Tutup klien di memori tanpa menghapus berkas sesi; Laravel set `auth_status = disconnected` (tidak di-*auto-reconnect* scheduler, sambung ulang tanpa OTP) | — | `{disconnected: true}` |
| `POST /accounts/{id}/logout` | Logout penuh dari Telegram & hapus folder sesi akun; Laravel set `auth_status = disconnected` (sambung ulang butuh OTP/2FA) | — | `{logged_out: true}` |
| `GET /accounts/{id}/chats` | Ambil daftar grup/supergroup yang diikuti akun | `?query=&limit=100` | Daftar `{chat_id, title, chat_type, is_forum, can_send_photos}` |
| `GET /accounts/{id}/chats/{chat_id}/topics` | Ambil daftar topik dari grup forum | `?query=&limit=100` | Daftar `{topic_id, title, is_closed}` via `getForumTopics` |
| `POST /accounts/{id}/store-bot/resolve` | Resolusi username bot toko ke `chat_id` akun | `{bot_username}` | `{chat_id, title}` |
| `GET /accounts/{id}/chats/{chat_id}/messages` | Ambil pesan promo terbaru dari chat bot toko | `?limit=30&from_message_id=0` | Hanya pesan foto (+ caption opsional): `{message_id, date_utc, caption, can_be_forwarded, photo_file_id}` |
| `GET /accounts/{id}/chats/{chat_id}/messages/{msg_id}/verify` | Validasi ulang sebelum forward (FR-03) | — | `{exists, can_be_forwarded, has_photo}` |
| `GET /accounts/{id}/files/{file_id}/download` | Unduh foto untuk cache preview privat Laravel | — | Stream bytes gambar (JPEG/PNG) |
| `POST /accounts/{id}/forward` | Teruskan pesan langsung atau jadwalkan (FR-05, FR-06) | `{from_chat_id, message_id, to_chat_id, topic_id?, schedule_date_utc?}` | Memanggil `forwardMessages` (`send_copy=false`). Mengembalikan `{accepted, temp_message_id?, scheduled_message_id?, error_code?, retry_after_seconds?, error_detail?}` |
| `POST /accounts/{id}/scheduled/cancel` | Batalkan pesan terjadwal pada grup target (FR-07) | `{chat_id, scheduled_message_id}` | Memanggil TDLib `deleteMessages(chat_id, [scheduled_message_id], revoke=true)`. Mengembalikan `{cancelled, already_missing, error_code?}` |
| `POST /accounts/{id}/reconcile` | Periksa bukti status target terjadwal/meragukan | `{chat_id, topic_id?, scheduled_message_id?, expected_after_utc, source_caption_prefix, sender_user_id, history_limit=50}` | Cek `getChatScheduledMessages` + `getChatHistory(limit=history_limit)` (scheduler memakai 50; tombol on-demand *Periksa Ulang* memakai 100). Mengembalikan `{evidence: "still_scheduled" \| "confirmed_sent" \| "inconclusive", sent_message_id?}` |

> **Catatan Kritis Uji Integrasi Tahap 1:** Pemetaan persis ID pesan sementara -> permanen pada `forwardMessages` (khususnya kombinasi `message_thread_id` + `messageSchedulingStateSendAtDate`) serta perilaku `deleteMessages` terhadap pesan terjadwal pada versi TDLib yang dipilih **wajib dibuktikan langsung** terhadap server Telegram nyata pada Tahap 1 sebelum Tahap 2 dimulai.

### 7.4 Webhook Event dari `tdlib-service` ke Laravel
Semua event yang diterima endpoint `/internal/tdlib/events` divalidasi tanda tangan HMAC-nya lalu diproses secara **idempoten** (melalui antrean ringan/transaksi DB dengan `SELECT ... FOR UPDATE`):
1. `auth_state_changed`: Memperbarui `telegram_accounts.auth_status`. Jika berubah ke `closed`/`wait_phone_number` secara tak terduga (sesi dicabut dari HP), set status ke `revoked` dan hentikan pemrosesan antrean akun tersebut.
2. `message_send_succeeded`: Mencocokkan `(chat_id, old_message_id)` dengan `dispatch_targets.temp_telegram_message_id`:
   - Jika `is_scheduled = true`: simpan `scheduled_message_id = new_message_id`, ubah status -> `scheduled` (`Terjadwal`).
   - Jika `is_scheduled = false`: simpan `sent_message_id = new_message_id`, ubah status -> `sent` (`Terkirim`).
3. `message_send_failed`: Mencocokkan `(chat_id, old_message_id)`:
   - Jika error `FLOOD_WAIT`: jalankan mekanisme cooldown akun (Bagian 8.3).
   - Selain itu: ubah status -> `failed` (`Gagal`) beserta `error_code` tersanitasi.
4. `scheduled_message_published`: Dipicu ketika `tdlib-service` melihat pesan keluar baru (`updateNewMessage` dari `sender_id == account.telegram_user_id`) di grup yang memiliki target berstatus `scheduled` mendekati waktu jadwalnya -> verifikasi kecocokan dan perbarui status -> `sent` (`Terkirim`) + `sent_message_id`.
5. `scheduled_message_deleted`: Dipicu saat TDLib menerima penghapusan pesan terjadwal yang tidak berasal dari request cancel kita. Sistem **tidak** langsung menandai `Terkirim` atau `Dibatalkan`, melainkan menjadwalkan job `ReconcileDispatchTargetJob` (delay 5 detik) untuk mencari bukti melalui `/reconcile`.

---

## 8. State Machine, Worker, Proteksi Anti-Ban, & Rekonsiliasi

### 8.1 State Machine Status Tujuan (`dispatch_targets.status`)

```mermaid
stateDiagram-v2
    [*] --> pending : Konfirmasi Pengiriman
    pending --> processing : Worker Claim Atomik
    pending --> cancelled : Dibatalkan Sebelum Diproses
    processing --> scheduled : TDLib Konfirmasi Terjadwal
    processing --> sent : TDLib Konfirmasi Terkirim
    processing --> failed : Error Permanen / Waktu Jadwal Lewat
    processing --> pending : FLOOD_WAIT Sebelum Masuk Telegram
    processing --> needs_check : Timeout / Crash Tanpa Bukti
    scheduled --> sent : Bukti Publikasi Terkonfirmasi
    scheduled --> cancelled : Konfirmasi Pembatalan Telegram
    scheduled --> needs_check : Hilang dari Antrean Tanpa Bukti Terbit
    needs_check --> scheduled : Periksa Ulang Menemukan Jadwal Aktif
    needs_check --> sent : Periksa Ulang / Konfirmasi Pemilik (owner_resolved)
    needs_check --> cancelled : Konfirmasi Pemilik (owner_resolved)
    needs_check --> failed : Konfirmasi Pemilik (owner_resolved)
```

**Label Tampilan di Dashboard:**
- `pending` -> **Menunggu**
- `processing` -> **Diproses**
- `scheduled` -> **Terjadwal**
- `sent` -> **Terkirim**
- `failed` -> **Gagal**
- `needs_check` -> **Perlu Dicek**
- `cancelled` -> **Dibatalkan**

**Aturan Status Terminal & Percobaan Ulang (UR-09):**
`sent`, `failed`, dan `cancelled` adalah status terminal pada `dispatch_targets` agar jejak audit tidak pernah tertimpa. Fitur **Coba Ulang Target Gagal** selalu membuat entitas `dispatches` baru (`parent_dispatch_id` menunjuk ke pengiriman asal) yang hanya memuat target berstatus `failed` yang dipilih pemilik setelah meninjau penyebabnya.

### 8.2 Eksekusi Atomik & Serial Per Akun
1. Saat pemilik mengonfirmasi pengiriman, dalam satu transaksi PostgreSQL sistem menyimpan `dispatches`, seluruh `dispatch_targets` (terdeduplikasi), dan `dispatch_events(created)`, lalu melempar satu job `ProcessAccountQueueJob(account_id)`.
2. `ProcessAccountQueueJob` mengambil *advisory/cache lock* eksklusif untuk `account_id` tersebut. Dengan cara ini:
   - **Akun A** memproses targetnya satu per satu secara berurutan (anti-burst).
   - **Akun B** dapat memproses targetnya secara paralel tanpa terhambat oleh Akun A.
3. Sebelum memanggil `/forward` untuk sebuah target:
   - Periksa `auth_status == ready`, `is_queue_paused == false`, `archived_at IS NULL`, dan `cooldown_until <= now()`.
   - Ambil satu target `pending` dengan `SELECT ... FOR UPDATE SKIP LOCKED`, ubah ke `processing`, catat `locked_at = now()`, commit ke PostgreSQL **sebelum** memanggil `tdlib-service`.
   - Verifikasi pesan sumber (`/verify`) sekali per pengiriman (atau bila belum diverifikasi dalam 30 detik terakhir). Jika pesan sumber dihapus atau `can_be_forwarded == false` (`PROTECTED_CONTENT`), gagalkan target saat ini dan sisa target `pending` pada pengiriman yang sama.
   - Jika mode `scheduled` dan `now() >= scheduled_for_utc - 15 detik`, tandai target `failed` (`SCHEDULE_TIME_PASSED`) tanpa mengirim langsung (FR-06).
4. Setelah satu target selesai diproses, worker memberi jeda acak (*pacing*): **3–7 detik** (immediate) atau **1–3 detik** (scheduled), lalu me-dispatch ulang `ProcessAccountQueueJob` untuk target `pending` berikutnya milik akun tersebut.

### 8.3 Pemetaan Error Telegram & Tindakan Sistem

| Kategori / Kode Error | Dampak ke Target | Dampak ke Akun / Pengiriman Lain | Pesan Dashboard (Actionable) |
| --- | --- | --- | --- |
| `FLOOD_WAIT_X` | Kembali ke `pending` dengan `next_retry_at = now + X + 5s` (jika belum masuk Telegram) | Set `cooldown_until` pada akun; semua target akun itu menunggu sampai cooldown habis | "Telegram membatasi sementara akun ini. Pengiriman dilanjutkan otomatis setelah [waktu WIB]." |
| `PEER_FLOOD` / `USER_RESTRICTED` | `Gagal` | Set `is_queue_paused = true`, `pause_reason = peer_flood`; bekukan sisa target `pending` akun itu sampai pemilik menindaklanjuti (pilih *Lanjutkan* atau *Batalkan sisa*) | "Akun mendapat pembatasan spam dari Telegram. Periksa @SpamBot lalu pilih lanjutkan atau batalkan antrean tertunda." |
| `SESSION_REVOKED` / `AUTH_KEY_UNREGISTERED` | `Gagal` | Set `auth_status = revoked`, `is_queue_paused = true`, `pause_reason = session_revoked`; bekukan sisa target `pending` akun itu sampai login ulang & konfirmasi pemilik | "Sesi Telegram akun ini dicabut. Silakan login ulang di menu Akun lalu tentukan nasib antrean tertunda." |
| `PROTECTED_CONTENT` / `MESSAGE_NOT_FOUND` | `Gagal` | Gagalkan sisa target `pending` pada pengiriman yang sama | "Pesan promo sumber tidak ditemukan atau diproteksi dari penerusan." |
| `CHAT_WRITE_FORBIDDEN` / `USER_BANNED_IN_CHANNEL` / `CHANNEL_PRIVATE` / `TOPIC_CLOSED` | `Gagal` | **Tidak** memengaruhi target lain; lanjut ke grup berikutnya (FR-08) | "Akun tidak memiliki izin mengirim ke grup/topik ini (atau topik ditutup)." |
| `SCHEDULE_TOO_MUCH` | `Gagal` | Lanjut ke target berikutnya | "Antrean pesan terjadwal pada grup ini penuh (batas 100 pesan Telegram)." |
| `SCHEDULE_TIME_PASSED` | `Gagal` | Lanjut ke target lain sesuai evaluasi waktunya | "Waktu jadwal sudah terlewat sebelum sempat didaftarkan ke Telegram. Buat pengiriman ulang atau kirim sekarang." |
| Timeout / Koneksi Terputus Sesudah Request | `Perlu Dicek` | Lanjut ke target lain; jadwal `Reconcile` 1 menit lagi. **Tanpa auto-retry.** | "Koneksi terputus saat menghubungi Telegram. Sedang diperiksa ulang; cek grup sebelum mencoba ulang." |

### 8.4 Prosedur Rekonsiliasi & Pembatalan
1. **Target `processing` macet (pasca-crash/restart):** Scheduler tiap 2 menit mencari target `processing` dengan `locked_at < now() - 2 menit` -> panggil `/reconcile`:
   - Jika ditemukan di antrean terjadwal -> `Terjadwal` (`scheduled_message_id` tersimpan).
   - Jika ditemukan terbit di riwayat grup -> `Terkirim` (`sent_message_id` tersimpan).
   - Jika tidak ada bukti pasti -> `Perlu Dicek`.
2. **Target `scheduled` melewati jam kirim (termasuk saat VPS sempat offline):** Scheduler tiap 2 menit mencari target `scheduled` dengan `scheduled_for_utc <= now() - 30 detik` -> panggil `/reconcile`:
   - Masih ada di `getChatScheduledMessages` -> tetap `Terjadwal`.
   - Tidak ada di antrean terjadwal, lalu ditemukan di `getChatHistory(limit=50)` dengan kecocokan `sender_user_id == akun`, rentang waktu `[scheduled_for_utc - 60s, scheduled_for_utc + 300s]`, dan kecocokan caption/forward -> **`Terkirim`**.
   - Tidak ada di antrean terjadwal dan tidak ditemukan dalam 50 pesan terakhir -> **`Perlu Dicek`** dengan alasan *"Pesan tidak lagi di antrean jadwal, namun bukti terbit tidak ditemukan pada 50 pesan terakhir grup. Periksa grup secara manual."*
3. **Pembatalan target & pengiriman (FR-07):**
   - **Target `pending` (baik mode `Kirim Sekarang` maupun `Jadwalkan`):** langsung ubah ke `cancelled` secara atomik di PostgreSQL (bisa per target atau sekaligus untuk seluruh sisa `pending` pada pengiriman yang sama melalui halaman `/dispatches/{id}` atau `/schedules`).
   - **Target `scheduled`:** catat event `cancel_requested`, panggil `/scheduled/cancel`.
     - Jika Telegram mengonfirmasi hapus -> **`Dibatalkan`**.
     - Jika `already_missing` (bertabrakan dengan pengiriman) -> langsung panggil `/reconcile`: bila ditemukan sudah terbit -> **`Terkirim`**; bila tidak ditemukan bukti kuat -> **`Perlu Dicek`**.
   - Jika sebuah grup dinonaktifkan di menu **Grup Tersimpan** padahal masih punya target `scheduled`, jadwal tersebut **tetap tampil** di menu **Jadwal** dengan penanda *"Grup nonaktif"* agar pemilik tetap bisa membatalkannya.
4. **Penyelesaian Status `Perlu Dicek` (`needs_check`):**
   - Worker **tidak pernah** melakukan *auto-retry* pada target `needs_check`.
   - Pemilik dapat menekan **Periksa Ulang Telegram** pada halaman `/dispatches/{id}` untuk menjalankan `/reconcile` on-demand dengan `history_limit = 100` (bisa memindahkan otomatis ke `Terjadwal` atau `Terkirim` bila bukti ditemukan).
   - Setelah memeriksa grup secara langsung di aplikasi Telegram, pemilik juga dapat melakukan **Resolusi Manual**: menandai target sebagai `Terkirim`, `Dibatalkan`, atau `Gagal` (dicatat dengan event audit `owner_resolved` + catatan opsional). Target yang dikonfirmasi pemilik sebagai `Gagal` otomatis memenuhi syarat UR-09 untuk tombol **Coba Ulang Target Gagal**.
5. **Pemulihan Antrean Tertunda Pasca-Gangguan Akun:**
   - Saat akun terhenti karena `PEER_FLOOD`, `SESSION_REVOKED`, `Putuskan Sementara`, atau `Logout`, jika masih ada target `pending` milik akun tersebut, sistem menetapkan `is_queue_paused = true` (beserta `pause_reason`) sehingga sisa target dibekukan dan tidak pernah otomatis dikirim diam-diam saat akun pulih.
   - Ketika pemilik mengklik **Lanjutkan Antrean** atau menyelesaikan login ulang sementara `is_queue_paused = true`, dashboard menampilkan jumlah target tertunda beserta waktu pembuatannya dan meminta pilihan eksplisit: **Lanjutkan sisa target tertunda** (`is_queue_paused = false`, antrean jalan) atau **Batalkan semua target tertunda** (ubah semua `pending` -> `cancelled` lalu `is_queue_paused = false`).

---

## 9. Keamanan, Privasi, dan Observabilitas

### 9.1 Keamanan
- **Transport:** Caddy memaksa HTTPS (redirect 80 -> 443), cookie sesi Laravel memakai `Secure`, `HttpOnly`, `SameSite=Lax`.
- **Isolasi Jaringan:** Hanya Caddy yang terbuka ke internet publik. `/internal/*` pada Laravel ditolak di Caddy (`respond /internal/* 403`) sehingga hanya bisa dipanggil dari `internal_net`.
- **Manajemen Rahasia:** `APP_KEY`, `TELEGRAM_API_ID`, `TELEGRAM_API_HASH`, `TDLIB_INTERNAL_TOKEN`, `TDLIB_WEBHOOK_SECRET`, dan kredensial PostgreSQL disimpan di file `.env` di luar repository (permission `600`) atau Docker Secrets.
- **Enkripsi Sesi TDLib:** Setiap akun Telegram memperoleh 32-byte key acak independen (`session_key_encrypted` di PostgreSQL, terenkripsi dengan `APP_KEY`). Folder sesi dipisah per `account_uuid`.
- **Sanitasi Log:** Custom log filter pada Laravel dan Python otomatis membuang/menyamarkan field sensitif (`code`, `password`, `phone_number`, `encryption_key_b64`, token, signature) sebelum ditulis ke stdout/file log.

### 9.2 Privasi & Penanganan Media Preview
- Dashboard hanya mengekspos pesan dari `store_bot_chat_id` yang dikonfigurasi; tidak ada endpoint UI untuk membaca chat pribadi lain milik akun.
- File gambar preview disimpan di `storage/app/private/previews/` (di luar `public/`) dan disajikan melalui route terautentikasi `GET /previews/{token}` dengan header `Cache-Control: private, max-age=3600`.
- Scheduler menghapus file preview yang melewati TTL secara otomatis.

### 9.3 Observabilitas
- Log terstruktur JSON di Laravel dan `tdlib-service` memuat `request_id`, `dispatch_id`, `dispatch_target_id`, `telegram_account_id`, `chat_id`, `topic_id`, `status_from`, `status_to`, dan `error_code`.
- Setiap perubahan status pada `dispatch_targets` otomatis menulis baris immutable ke `dispatch_events` sehingga pemilik bisa melihat kronologi lengkap di halaman detail riwayat.

---

## 10. Spesifikasi Antarmuka Pengguna (5 Halaman Inti)

Menggunakan **Blade + Tailwind CSS + Alpine.js** dengan layout navigasi sidebar sederhana (responsif mobile untuk pengecekan cepat dari HP pemilik):

1. **Menu Akun (`/accounts`)**
   - Kartu per akun menampilkan: label akun, username/ID Telegram, badge status (`Siap`, `Terputus Sementara`, `Perlu Login`, `Cooldown s.d. HH:mm WIB`, `Dijeda: PeerFlood`, `Sesi Dicabut`), konfigurasi `@bot_toko`, indikator jumlah target `Menunggu` yang tertunda (jika ada), serta tombol aksi yang terpisah jelas:
     - **Hubungkan Kembali** (tanpa OTP jika sesi masih tersimpan) / **Login Ulang** (wizard OTP/2FA jika sesi dicabut atau habis logout).
     - **Lanjutkan Antrean** / **Batalkan Antrean Tertunda** (muncul saat akun pulih dari `PeerFlood`/`revoked` dan masih memiliki target `pending`).
     - **Putuskan Sementara** (`/disconnect`, simpan berkas sesi) dan **Logout & Hapus Sesi** (`/logout`, butuh dialog konfirmasi).
     - **Arsipkan Akun** (soft-delete `archived_at` untuk akun yang tidak dipakai lagi, dengan peringatan jika masih ada jadwal aktif; riwayat & grup tersimpan tetap aman).
   - Alur login bertahap (modal/halaman wizard): Input Label & Nomor HP -> Input Kode OTP -> Input Kata Sandi 2FA (muncul hanya jika diminta TDLib) -> Selesai (`Siap`).
2. **Menu Grup Tersimpan (`/accounts/{account}/groups`)**
   - Pemilih akun di bagian atas.
   - Panel *"Tambah dari Telegram"* (sinkronisasi daftar grup akun + cari nama grup; jika `is_forum = true`, wajib/bisa memilih topik promosi dari dropdown `getForumTopics`).
   - Daftar grup tersimpan dengan filter pencarian & tag, inline edit tag, catatan aturan posting (mis. *"Maks 1x/2 jam, topik LPM"*), serta toggle Aktif/Nonaktif.
3. **Menu Buat Pengiriman (`/dispatches/create`)**
   - **Langkah 1 — Pilih Akun Pengirim:** hanya akun berstatus `Siap` (tidak sedang `revoked`/`paused`).
   - **Langkah 2 — Pilih Pesan Broadcast:** memuat daftar pesan foto+caption terbaru dari chat bot toko akun terpilih + tombol muat ulang; klik satu pesan untuk melihat **Preview Foto & Caption** lengkap beserta indikator *"Dapat Diteruskan"*.
   - **Langkah 3 — Pilih Tujuan & Waktu:** pilih grup individual, pilih beberapa grup, atau pilih satu/beberapa **Tag**; sistem langsung menampilkan daftar tujuan akhir yang sudah **terdeduplikasi** (dengan badge jumlah akhir + catatan aturan posting tiap grup) dan memungkinkan pemilik menghapus centang grup tertentu sebelum konfirmasi. Pilih mode **Kirim Sekarang** atau **Jadwalkan Sekali Kirim (Tanggal & Jam WIB)**.
   - **Langkah 4 — Ringkasan & Konfirmasi:** menampilkan kartu ringkasan final (Akun Pengirim, Preview Foto & Caption, Daftar Tujuan Final + Topik, Waktu Kirim WIB) dengan `idempotency_key` tersembunyi.
4. **Menu Jadwal (`/schedules`)**
   - Menampilkan semua pengiriman yang masih memiliki minimal 1 target berstatus `Terjadwal` atau `Menunggu` (mode terjadwal), diurutkan dari waktu WIB terdekat.
   - Rincian per target menampilkan status, penanda *"Grup Nonaktif"* bila ada, tombol **Batalkan Target**, serta tombol **Batalkan Semua yang Belum Terkirim** pada level pengiriman.
5. **Menu Riwayat (`/dispatches` & `/dispatches/{id}`)**
   - Filter menurut Akun, Status, dan rentang tanggal WIB.
   - Halaman detail menampilkan metadata pengiriman, preview pesan (bila masih dalam TTL cache) + cuplikan caption, tabel hasil per tujuan (nama grup & topik snapshot, badge status, waktu WIB, pesan alasan error/catatan rekonsiliasi), kronologi `dispatch_events`, serta tombol aksi kontekstual:
     - **Batalkan Target / Batalkan Sisa Menunggu** untuk target yang masih berstatus `Menunggu` (termasuk pada mode `Kirim Sekarang` yang sedang berjalan atau tertunda *cooldown*).
     - **Periksa Ulang Telegram** dan **Resolusi Manual** (`Tandai Terkirim` / `Tandai Dibatalkan` / `Tandai Gagal`) khusus untuk target berstatus `Perlu Dicek`.
     - **Coba Ulang Target Gagal** (hanya muncul jika ada target berstatus `Gagal`).

---

## 11. Peta Tahapan Pengembangan & Kriteria Lulus

Pengembangan dibagi menjadi **4 Tahap Berurutan** dengan gerbang verifikasi (*verification gate*) sebelum lanjut ke tahap berikutnya:

| Tahap | Lingkup Pekerjaan | Kriteria Lulus (*Acceptance Gate*) |
| --- | --- | --- |
| **Tahap 1: Spike & Uji Integrasi TDLib** | Setup Docker Compose minimal (`tdlib-base`, `tdlib-service`, `postgres`), implementasi endpoint login/2FA, resolve bot toko, list pesan foto, `forwardMessages` langsung & terjadwal, `deleteMessages` jadwal, dan penangkapan event TDLib. | Diuji pada 1 akun nyata + 2 grup uji (1 biasa, 1 forum bertopik): foto, caption, format teks, dan atribusi forward identik dengan forward manual; pesan terjadwal terbit saat client offline; pembatalan jadwal terkonfirmasi; versi `libtdjson` dan pemetaan event JSON dikunci. |
| **Tahap 2: Fondasi Dashboard Multi-Akun & Grup** | Setup proyek Laravel + Blade + Tailwind, skema migrasi PostgreSQL lengkap, auth privat single-owner, integrasi HTTP+HMAC dengan `tdlib-service`, halaman **Akun** dan **Grup Tersimpan** (topik, tag, aktif/nonaktif). | 2 akun Telegram terhubung secara paralel dengan DB sesi terpisah; gangguan/logout Akun A tidak memengaruhi Akun B; grup yang masuk lewat 2 tag tumpang tindih hanya terhitung 1 kali. |
| **Tahap 3: Pengiriman, Jadwal, Pembatalan & Riwayat** | Halaman **Buat Pengiriman** (termasuk preview foto privat + TTL cleanup + idempotensi), worker serial per akun + pacing, halaman **Jadwal** & pembatalan per target/batch, halaman **Riwayat** & fitur retry target gagal. | Pengiriman langsung & terjadwal WIB berfungsi end-to-end; jadwal berjalan saat dashboard ditutup; pembatalan per tujuan & kasus pesan terlanjur terkirim tercatat akurat; retry hanya menyasar target `Gagal`. |
| **Tahap 4: Uji Kegagalan, Rekonsiliasi & Rilis Terbatas** | Pengujian menyeluruh skenario error & pemulihan (sesi dicabut, izin grup dicabut, konten diproteksi, kegagalan parsial 1 dari N grup, klik konfirmasi ganda, `FLOOD_WAIT`, restart container saat `processing`, offline saat jam jadwal), hardening Caddy HTTPS + sanitasi log. | Semua skenario uji kegagalan lulus tanpa *double-send*, tanpa kebocoran rahasia di log, dan status `Perlu Dicek` bekerja jujur; siap rilis terbatas ke beberapa grup LPM terpilih. |

---

## 12. Batas Tanggung Jawab Builder (*What's Left to the Builder*)

Detail berikut sengaja diserahkan kepada implementer pada tahap penyusunan rencana kode (`writing-plans`) dan eksekusi:
- Penamaan internal class Service, Action, Job, FormRequest, dan struktur komponen Blade Laravel.
- Penataan modul internal di dalam `tdlib-service` (mis. pemisahan router FastAPI, wrapper ctypes `libtdjson`, dan dispatcher event).
- Pemilihan versi minor terbaru yang stabil untuk Laravel (12.x/13.x), PHP (8.3/8.4), Python (3.12+), FastAPI, dan Tailwind CSS (versi dikunci saat inisialisasi proyek).
- Konfigurasi linter, static analysis, dan struktur test suite (Pest/PHPUnit untuk Laravel, pytest untuk `tdlib-service`).

---

## 13. Roadmap Pengembangan Lanjutan (Fase 2 — Setelah V1 Stabil)

Arsitektur V1 disiapkan agar transisi ke Fase 2 tidak memerlukan perombakan skema inti:
1. **Pengiriman Multi-Akun dalam Satu Layar:** Menambahkan tabel `campaigns` sebagai pengelompok di atas beberapa `dispatches` (satu `dispatch` tetap merepresentasikan 1 akun pengirim agar isolasi dan anti-ban tetap utuh).
2. **Dukungan Album (*Media Group*) & Tipe Pesan Lain:** Memperluas `source_message_id` menjadi daftar `source_message_ids` (`BIGINT[]`) dengan dukungan `forwardMessages` multi-ID dalam satu album.
3. **Template Pengiriman & Jadwal Berulang:** Menambahkan tabel `dispatch_templates` dan `recurring_schedules` yang memicu pembuatan `dispatches` baru secara periodik.
4. **Analitik & Integrasi Draft Bot Toko:** Menambahkan pencatatan metrik lintas kampanye serta endpoint integrasi draft dari bot toko Rajahemat.
