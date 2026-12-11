# TeleForwarder — Rajahemat Studio

**Platform Automasi Forward Promo Telegram Multi-Akun yang Cerdas, Aman dari Anti-Spam, dan Siap Produksi.**

> Ubah rutinitas forward promo manual yang menyita waktu dan berisiko kena limit Telegram menjadi operasi pemasaran otomatis yang terukur, terjadwal di jam aktif manusia, dan mudah dipantau dari satu dashboard privat.

![Laravel 13](https://img.shields.io/badge/Laravel-13-FF2D20?style=flat-square&logo=laravel&logoColor=white)
![PHP 8.4 FrankenPHP](https://img.shields.io/badge/PHP-8.4%20FrankenPHP-777BB4?style=flat-square&logo=php&logoColor=white)
![Python FastAPI](https://img.shields.io/badge/Python%203.12-FastAPI%20%2B%20TDLib-009688?style=flat-square&logo=fastapi&logoColor=white)
![PostgreSQL 16](https://img.shields.io/badge/PostgreSQL-16-4169E1?style=flat-square&logo=postgresql&logoColor=white)
![Docker Ready](https://img.shields.io/badge/Docker-6%20Containers-2496ED?style=flat-square&logo=docker&logoColor=white)
![Tests Passing](https://img.shields.io/badge/Automated%20Tests-156%20Passing-0D9488?style=flat-square)

---

## Ringkasan Nilai Produk

| Mengapa Bisnis Memilih TeleForwarder? | Dampak Langsung ke Operasional Anda |
| --- | --- |
| **Native Forward via TDLib Resmi** | Foto, caption, format teks, dan atribusi bot toko terkirim persis seperti forward manual dari aplikasi Telegram. |
| **Distribusi Multi-Akun Anti-Spam** | Beban grup dibagi merata dan diacak antar akun pada jam aktif manusia (mis. `09:00–21:00 WIB`, jeda `3–4 jam`), menekan risiko `PEER_FLOOD` dan blokir grup publik. |
| **Deteksi Grup Support Foto Otomatis** | Sistem mengecek izin kirim gambar tiap grup sebelum Anda memilih target — tidak ada lagi kuota terbuang ke grup *text-only*. |
| **Penjadwalan Native Server Telegram** | Jadwal terdaftar langsung di server Telegram; promo tetap terbit tepat waktu meski browser atau laptop Anda ditutup. |
| **Self-Hosted & Keamanan Berlapis** | Berjalan penuh di VPS Anda sendiri dengan enkripsi sesi per akun, isolasi jaringan Docker 3 lapis, dan dashboard privat tanpa registrasi publik. |

---

## Daftar Isi

1. [Latar Belakang Project](#1-latar-belakang-project)
2. [User Story](#2-user-story)
3. [User Requirements](#3-user-requirements)
4. [Software Requirements](#4-software-requirements)
5. [Core Features](#5-core-features)
6. [Alur Kerja Sistem](#6-alur-kerja-sistem)
7. [Tech Stack](#7-tech-stack)
8. [Struktur Direktori Project](#8-struktur-direktori-project)
9. [Kesimpulan](#9-kesimpulan)
10. [Lampiran Teknis: Deploy, Update & Testing](#lampiran-teknis-deploy-update--testing)

---

## 1. Latar Belakang Project

Bagi pelaku bisnis digital, agensi promosi, dan pengelola toko di ekosistem Telegram, menyebarkan materi promosi ke puluhan hingga ratusan grup komunitas (LPM, forum jual-beli, dan grup niche) adalah kanal akuisisi pelanggan yang sangat efektif. Namun, menjalankan proses ini secara manual — atau menggunakan skrip *auto-blast* konvensional — memunculkan empat masalah serius:

1. **Menyita Waktu & Tidak Konsisten**
   Meneruskan pesan bergambar satu per satu ke puluhan grup setiap beberapa jam membutuhkan tenaga admin terus-menerus dan sangat rawan terlewat di jam ramai.
2. **Risiko Tinggi Terkena Anti-Spam Telegram**
   Mengirim pesan serentak dari satu akun, terlalu rapat, atau pada jam tidak wajar (dini hari) cepat memicu pembatasan `FLOOD_WAIT`, `PEER_FLOOD`, hingga larangan mengirim pesan di grup publik oleh `@SpamBot`.
3. **Tumpang Tindih Antar-Akun**
   Saat tim mengelola beberapa akun Telegram yang bergabung di grup-grup yang sama, sering terjadi pengiriman ganda ke grup yang sama dalam waktu berdekatan — terlihat seperti spam di mata admin grup maupun sistem Telegram.
4. **Target Gagal Terkirim Tanpa Disadari**
   Banyak grup komunitas membatasi pengiriman media foto bagi member biasa, sementara daftar grup harus disimpan satu per satu tanpa visibilitas izin kirim foto maupun riwayat status pengiriman yang jelas.

**TeleForwarder (Rajahemat Studio)** lahir sebagai solusi menyeluruh: sebuah platform web privat yang menggabungkan keandalan **TDLib (Telegram Database Library)** dengan orkestrasi **Laravel 13**, manajemen kampanye multi-akun yang menyerupai perilaku manusia, serta antarmuka modern **Telegram Studio** yang intuitif untuk dipakai setiap hari.

---

## 2. User Story

Dirancang berdasarkan kebutuhan nyata operasional pemasaran Telegram:

### Sebagai Pemilik Bisnis / Admin Promo
- **Manajemen Akun Terpusat:** *"Saya ingin menghubungkan banyak akun Telegram dari satu dashboard web tanpa berpindah perangkat, agar seluruh aset akun promo mudah dikendalikan dan dipantau kesehatannya."*
- **Simpan & Seleksi Grup Cepat:** *"Saya ingin memilih banyak grup sekaligus dari Telegram dan langsung melihat grup mana yang mengizinkan kirim foto, agar saya tidak membuang waktu menyimpan grup satu per satu atau mengirim gambar ke grup yang melarang foto."*
- **Kampanye Aman Anti-Spam:** *"Saya ingin melihat seluruh grup yang diikuti bersama oleh beberapa akun saya, lalu menjadwalkan pengiriman secara acak di jam aktif manusia dengan jeda aman, agar promo rutin berjalan otomatis tanpa membuat akun terkena ban."*
- **Pengiriman Cepat & Jadwal Massal:** *"Saat ada promo kilat, saya ingin memilih satu pesan foto dari bot toko, menentukan target grup/tag, dan langsung menjadwalkan hingga 50 slot waktu sekaligus dalam hitungan detik."*

### Sebagai Operator Ekspansi Grup
- **Join Grup Massal Terukur:** *"Saya ingin menyalin daftar link grup dari satu akun lalu menempelkannya untuk di-join otomatis oleh akun lain dengan jeda aman, agar seluruh akun promo memiliki jangkauan grup yang seragam."*
- **Audit & Pemulihan Mudah:** *"Ketika ada pengiriman yang gagal atau menggantung, saya ingin melihat penyebab pastinya dalam bahasa yang jelas dan cukup mengklik satu tombol untuk mengulang khusus target yang gagal saja."*

### Sebagai Technical Buyer / System Administrator
- **Deploy Praktis & Aman:** *"Saya ingin menjalankan seluruh sistem di VPS Ubuntu sendiri lewat Docker Compose dengan isolasi jaringan dan enkripsi sesi, agar data klien dan akun Telegram sepenuhnya berada di bawah kendali saya."*

---

## 3. User Requirements

Untuk memastikan pengalaman pengguna yang cepat, nyaman, dan bebas hambatan operasional, sistem memenuhi kebutuhan pengguna berikut:

| Kategori | Kebutuhan Pengguna |
| --- | --- |
| **Kemudahan Onboarding** | Login akun Telegram dilakukan langsung dari browser melalui wizard terpandu (*Nomor HP → OTP → 2FA*) tanpa perlu akses terminal setiap menambah akun. |
| **Efisiensi Pengelolaan Grup** | Mendukung **multi-select** saat memuat grup dari Telegram, penyimpanan massal dengan tag & catatan posting, dukungan topik forum, serta salin link satuan maupun massal. |
| **Kejelasan Status Media** | Setiap grup menampilkan indikator visual yang jelas (**Support Foto**, **Foto Dibatasi**, atau **Belum Dicek**) lengkap dengan tombol filter dan seleksi instan **Pilih Support Foto**. |
| **Fleksibilitas Pengiriman** | Mendukung dua pola kerja: **Kampanye Multi-Akun** (rotasi & pengacakan otomatis lintas akun) serta **Kirim Cepat 1 Akun** (langsung atau terjadwal massal). |
| **Transparansi & Kendali Penuh** | Semua jadwal aktif dan riwayat pengiriman tercatat per grup dalam zona waktu **WIB**, lengkap dengan tombol pembatalan, pemeriksaan ulang ke Telegram, dan coba ulang target gagal. |
| **Pengalaman Visual Modern** | Antarmuka **Telegram Studio** yang bersih, responsif untuk desktop maupun mobile, dilengkapi ikon Font Awesome dan hierarki informasi yang langsung terbaca dalam sekali lihat. |

---

## 4. Software Requirements

### A. Functional Requirements (Kebutuhan Fungsional)

1. **Autentikasi Privat Pemilik** — Akses dashboard terkunci untuk akun pemilik terdaftar; registrasi publik dinonaktifkan sepenuhnya.
2. **Manajemen Siklus Hidup Akun Telegram** — Menambah, menghubungkan (OTP/2FA), memutus sementara, menyambung ulang, logout, mengarsipkan akun, menautkan bot toko (`STORE_BOT_USERNAME`), serta melanjutkan atau membatalkan antrean akun yang dijeda.
3. **Sinkronisasi Grup, Topik Forum, & Cek Izin Foto** — Memuat daftar grup dan topik forum dari TDLib, menyimpan satuan maupun massal (hingga 200 grup per submit), menyinkronkan link grup publik/undangan, serta mengecek izin kirim foto berdasarkan aturan grup **dan** status keanggotaan akun (Admin/Creator, Member, Restricted, Left/Banned).
4. **Automasi Join Grup Berbasis Antrean** — Memproses hingga 30 link grup per batch (`t.me/username`, `t.me/+hash`, `t.me/joinchat/hash`, `@username`) untuk banyak akun dengan jeda acak `30–60 detik` dan penanganan `FLOOD_WAIT`.
5. **Orkestrasi Kampanye Multi-Akun** — Membangun matriks grup bersama lintas akun, mencocokkan pesan promo bot toko secara otomatis antar-akun berdasarkan kesamaan caption, menghasilkan jadwal acak di jam aktif manusia (`1–7 hari`), menyediakan preview & tombol **Acak Ulang**, dan mengeksekusi penyimpanan secara atomik dan idempoten.
6. **Pengiriman Promo & Penjadwalan Native** — Meneruskan pesan foto + caption secara *native forward* (langsung atau terjadwal hingga 50 slot waktu per submit, rentang `+2 menit` hingga `+365 hari`), deduplikasi otomatis target `(chat_id, topic_id)`, pengacakan jeda antar-grup (*staggering* `20–45 detik`), serta peringatan batas aman harian.
7. **Webhook, Rekonsiliasi & Deteksi Stuck** — Menerima event real-time dari TDLib via HMAC-SHA256, merekonsiliasi target menggantung secara berkala, mendeteksi jadwal melewati batas waktu (>15 menit) sebagai `SCHEDULE_STUCK_IN_TELEGRAM`, serta menyediakan retry khusus target gagal.

### B. Non-Functional Requirements (Kebutuhan Non-Fungsional)

| Aspek | Standar yang Diterapkan |
| --- | --- |
| **Keamanan & Privasi** | Enkripsi database sesi TDLib per akun (kunci terenkripsi via `APP_KEY`), token autentikasi internal + HMAC-SHA256 webhook, blokir akses publik ke `/internal/*` dan `/index.php/*` di Caddy, redaksi otomatis OTP/password/token dari seluruh log aplikasi. |
| **Isolasi Jaringan** | 3 jaringan Docker terpisah: `edge_net` (Caddy ↔ Web), `internal_net` (tanpa akses internet untuk DB/Queue/Scheduler/TDLib internal), dan `telegram_egress_net` (khusus koneksi MTProto TDLib ke server Telegram). |
| **Keandalan & Idempotensi** | Perlindungan idempotensi berbasis UUID/UUIDv5 mencegah duplikasi pengiriman akibat klik ganda atau retry jaringan; *queue lock* per akun mencegah bentrok antara proses forward dan join grup. |
| **Kecepatan & Kemandirian Aset** | Seluruh aset UI (Tailwind CSS v4, Alpine.js, Font Awesome 7, font `DM Sans` & `IBM Plex Mono`) di-bundle lokal via Vite tanpa ketergantungan CDN eksternal. |
| **Kualitas Teruji** | Tercakup **156 automated tests** (112 tes fitur/unit Laravel PHPUnit + 44 tes microservice Python Pytest) yang memverifikasi alur bisnis, keamanan, error policy, dan konkurensi. |

### C. Spesifikasi Minimum Lingkungan

- **Server Produksi (VPS):** Ubuntu 22.04 / 24.04 LTS (64-bit), minimal **2 vCPU, 4 GB RAM, 30 GB SSD** + Swap 4 GB, Docker Engine & Docker Compose v2, kredensial Telegram API (`API_ID` & `API_HASH` dari `my.telegram.org`).
- **Akses Web:** Mendukung **Domain + HTTPS otomatis (Let's Encrypt via Caddy)** maupun **Akses langsung via IP VPS (HTTP `:80`)**.
- **Pengembangan Lokal:** PHP 8.3/8.4+, Composer, Node.js 20+, Python 3.12+.

---

## 5. Core Features

### 1. Manajemen Multi-Akun Telegram (`/accounts`)
Kelola seluruh akun promo Telegram dari satu tempat tanpa ribet berpindah aplikasi.
- Wizard login langsung dari web (**Nomor Telepon → OTP → Password 2FA**).
- Setiap akun berjalan di ruang sesi TDLib terenkripsi dan terisolasi (`/data/sessions/<account_uuid>`).
- Penautan otomatis **Bot Toko** (`@rajahemat_bot` atau bot pilihan Anda) sebagai sumber broadcast resmi.
- Kontrol penuh per akun: *Reconnect*, *Putus Koneksi*, *Logout*, *Arsipkan*, serta tombol *Lanjutkan* / *Batalkan Antrean* bila akun terjeda oleh perlindungan anti-spam.

### 2. Grup Tersimpan, Multi-Select Massal & Deteksi Support Foto (`/groups`)
Atur ratusan grup target dengan jauh lebih cepat dan terstruktur.
- **Muat & Simpan Banyak Grup Sekaligus:** Centang banyak grup dari Telegram dalam satu layar, terapkan Tag & Catatan Aturan Posting secara massal, lalu simpan sekaligus tanpa mengulang satu per satu. Grup Forum tetap mendukung pemilihan topik spesifik.
- **Deteksi Support Media Gambar (`can_send_photos`):** Setiap grup otomatis diperiksa izin kirim fotonya saat dimuat, dan dapat dicek ulang kapan saja lewat tombol **Cek Support Foto**. Status ditampilkan jelas (**Support Foto**, **Foto Dibatasi**, **Belum Dicek**) dengan filter dan tombol **Pilih Support Foto** satu klik.
- **Tag & Salin Link Lintas Akun:** Kelompokkan grup dengan Tag per akun, sinkronkan link grup otomatis dari Telegram, dan salin link satuan maupun massal (mendukung HTTPS maupun HTTP IP) untuk mempercepat ekspansi ke akun lain.

### 3. Join Grup Otomatis Anti-Spam (`/group-joins`)
Perluas jangkauan akun-akun baru secara otomatis tanpa membuka link satu per satu.
- Tempel hingga **30 link grup per batch** (`https://t.me/username`, `t.me/+hash`, `t.me/joinchat/hash`, `@username`) dan pilih beberapa akun sekaligus.
- Berjalan di latar belakang dengan jeda acak aman (**30–60 detik** antar-join per akun), penanganan otomatis `FLOOD_WAIT`, dan laporan status rinci (*Berhasil Join*, *Sudah Member*, *Menunggu Approval*, *Gagal*).

### 4. Kampanye Multi-Akun & Penjadwalan Jam Aktif Manusia (`/campaigns/create`)
Fitur unggulan untuk menjaga keamanan akun sekaligus memaksimalkan jangkauan promosi jangka panjang.
- **Matriks Grup Bersama Lintas Akun:** Menampilkan seluruh grup yang diikuti oleh beberapa akun sekaligus, lengkap dengan filter *Semua Grup*, *Grup Bersama ≥2 Akun*, dan *Support Foto*.
- **Pencocokan Pesan Bot Toko Otomatis:** Pilih satu pesan promo di akun referensi; sistem otomatis mencocokkan pesan yang sama pada akun-akun lain berdasarkan caption.
- **Distribusi Acak & Jam Aktif Manusia:** Tentukan rentang hari (`1–7 hari`), jam aktif (mis. `09:00–21:00 WIB`), interval sesi (`3–4 jam`), batas grup per sesi, dan jeda antar-grup (`20–45 detik`). Sistem membagi grup secara adil tanpa tabrakan antar-akun.
- **Preview & Acak Ulang:** Tinjau seluruh jadwal per sesi sebelum disimpan, acak ulang bila perlu, lalu konfirmasi sekali klik.

### 5. Pengiriman Promo Cepat & Penjadwalan Massal (`/dispatches/create`)
Cocok untuk broadcast kilat maupun jadwal rutin satu akun.
- **Native Forward + Preview Langsung:** Lihat pratinjau foto & caption dari bot toko serta status proteksi konten sebelum dikirim.
- **Seleksi Target Cerdas:** Pilih lewat Tag, Grup Individual, *Filter Foto*, *Pilih Support Foto*, atau *Pilih Semua* dengan deduplikasi otomatis.
- **Dua Mode Pengiriman:** **Kirim Sekarang** (jeda acak `3–7 detik`) atau **Jadwalkan WIB** hingga **50 slot waktu sekaligus** dalam satu submit (`+1 Jam` / `+Besok Jam Sama`), dilengkapi *staggering* acak antar-grup dan pengingat batas aman anti-spam.

### 6. Manajemen Jadwal, Deteksi Stuck & Riwayat Rekonsiliasi (`/schedules` & `/dispatches`)
Pantau setiap pengiriman dari antrean hingga benar-benar terbit di grup tujuan.
- **Native Telegram Schedule:** Pesan terjadwal disimpan langsung di server Telegram dan dapat dibatalkan kapan saja per grup maupun sisa antrean sekaligus.
- **Pemantauan Status Real-Time:** Pelacakan transparan (*Menunggu*, *Diproses*, *Terjadwal*, *Terkirim*, *Gagal*, *Perlu Dicek*, *Dibatalkan*), deteksi otomatis jadwal menggantung (`SCHEDULE_STUCK_IN_TELEGRAM`), tombol **Periksa Ulang Telegram**, **Resolusi Manual**, dan **Coba Ulang Target Gagal**.

---

## 6. Alur Kerja Sistem

### A. Alur Kerja Operasional Pengguna

```mermaid
flowchart LR
    A["1. Hubungkan Akun\n(OTP / 2FA & Bot Toko)"] --> B["2. Join & Simpan Grup\n(Multi-Select + Cek Support Foto)"]
    B --> C{"3. Pilih Strategi Kirim"}
    C -->|Skala Besar & Anti-Spam| D["Kampanye Multi-Akun\n(Bagi Acak di Jam Aktif)"]
    C -->|Promo Kilat 1 Akun| E["Kirim Cepat / Jadwal Massal\n(Hingga 50 Slot WIB)"]
    D --> F["4. Antrean Worker & TDLib\n(Native Forward + Pacing Aman)"]
    E --> F
    F --> G["5. Webhook & Rekonsiliasi\n(Pantau Jadwal & Riwayat)"]
```

### B. Arsitektur Container & Isolasi Jaringan

Seluruh sistem dikemas dalam **6 container Docker** dengan pemisahan jaringan 3 lapis untuk keamanan dan stabilitas produksi:

```mermaid
flowchart LR
    User["Browser Pemilik"] -->|HTTPS 443 / HTTP 80| Caddy["caddy (Caddy 2 Edge Proxy)"]
    subgraph edge_net["edge_net (Jaringan Publik Terbatas)"]
        Caddy --> Web["web (Laravel 13 + FrankenPHP)"]
    end
    subgraph internal_net["internal_net (Terisolasi Tanpa Internet)"]
        Web --> PG["postgres (PostgreSQL 16)"]
        Worker["worker (Laravel Queue)"] --> PG
        Scheduler["scheduler (Laravel Scheduler)"] --> PG
        Web <-->|Internal Token & Webhook HMAC| TDLib["tdlib-service (FastAPI + libtdjson.so)"]
        Worker --> TDLib
        Scheduler --> TDLib
    end
    subgraph telegram_egress_net["telegram_egress_net (Khusus MTProto)"]
        TDLib -->|MTProto| Telegram["Server Telegram"]
    end
```

| Service Container | Peran Utama dalam Sistem |
| --- | --- |
| `caddy` | Reverse proxy tepi, penerbitan SSL HTTPS otomatis (Let's Encrypt) atau mode HTTP `:80`, header keamanan, dan pemblokiran rute `/internal/*`. |
| `web` | Menyajikan dashboard **Telegram Studio** berbasis Laravel 13 + FrankenPHP dan menerima webhook terverifikasi HMAC dari `tdlib-service`. |
| `worker` | Memproses antrean forward promo dan join grup per akun secara terukur dengan *account lock*, jeda aman, dan kebijakan error Telegram. |
| `scheduler` | Menjalankan sinkronisasi sesi TDLib (tiap 1 menit), rekonsiliasi status & deteksi jadwal menggantung (tiap 2 menit), serta pembersihan cache preview (tiap 1 jam). |
| `tdlib-service` | Microservice Python FastAPI yang mengendalikan klien `libtdjson.so` multi-akun dan meneruskan event real-time ke Laravel. |
| `postgres` | Basis data relasional PostgreSQL 16 untuk menyimpan akun, grup, izin media, tag, kampanye, jadwal, riwayat event, session, dan antrean. |

---

## 7. Tech Stack

| Lapisan | Teknologi & Versi | Kegunaan |
| --- | --- | --- |
| **Frontend & UI** | Blade, Tailwind CSS v4, Alpine.js 3, Vite 8, Font Awesome 7 Free, `DM Sans` & `IBM Plex Mono` (self-hosted) | Antarmuka **Telegram Studio** yang cepat, responsif, dan bebas dependensi CDN eksternal. |
| **Backend Web & Queue** | PHP 8.4 (FrankenPHP), Laravel 13, Laravel Queue (`database`), Laravel Scheduler | Orkestrasi dashboard, validasi jadwal, perencanaan kampanye multi-akun, rekonsiliasi, dan manajemen antrean. |
| **Telegram Core Engine** | Python 3.12, FastAPI, Uvicorn, Pydantic v2, HTTPX, TDLib (`libtdjson.so` pinned C++ build) | Eksekusi protokol MTProto native Telegram (*native forward*, *native schedule*, forum topics, permission check, join link). |
| **Database & Edge Proxy** | PostgreSQL 16 Alpine, Caddy 2 Alpine | Penyimpanan transaksional yang tangguh, SSL otomatis, dan proteksi rute internal. |
| **Container & DevOps** | Docker, Docker Compose v2, UFW Firewall, Bash smoke-test | Deployment satu paket yang konsisten, terisolasi, dan mudah direplikasi di VPS mana pun. |
| **Quality Assurance** | PHPUnit 12 (112 tests, 1.435 assertions), Pytest + pytest-asyncio (44 tests) | Menjamin stabilitas logika bisnis, isolasi akun, keamanan webhook, dan ketahanan terhadap gangguan jaringan. |

---

## 8. Struktur Direktori Project

```text
TeleForwarder/
├── apps/
│   └── web/                                 # Aplikasi utama Laravel 13 (Dashboard, API internal, Worker, Scheduler)
│       ├── app/
│       │   ├── Console/Commands/            # CLI create-owner, sync-tdlib-clients, reconcile-stale, prune-previews
│       │   ├── Http/Controllers/            # Account, SavedGroup, GroupJoin, Dispatch, Campaign, Schedule, History, Webhook
│       │   ├── Http/Middleware/             # Verifikasi HMAC webhook TDLib, Request ID, Security Headers
│       │   ├── Jobs/                        # Worker antrean forward, antrean join grup, & rekonsiliasi target
│       │   ├── Logging/                     # Redaksi otomatis data sensitif (OTP, password 2FA, token)
│       │   ├── Models/                      # Eloquent model (TelegramAccount, SavedGroup, Tag, Dispatch, GroupJoin, dll.)
│       │   └── Services/                    # CampaignPlanner, ScheduleGenerator, DispatchCreator, TdlibClient, ErrorPolicy
│       ├── database/migrations/             # Skema PostgreSQL lengkap (akun, grup, izin media, dispatch, join batch)
│       ├── resources/                       # Blade views tema Telegram Studio, CSS Tailwind v4, dan JS Alpine
│       └── tests/Feature/                   # 112 automated tests Laravel (PHPUnit 12)
├── services/
│   └── tdlib-service/                       # Microservice Python FastAPI + wrapper C++ libtdjson.so
│       ├── app/                             # API endpoint, ClientManager multi-akun, webhook dispatcher, error mapper
│       └── tests/                           # 44 automated tests TDLib (Pytest dengan FakeTdBackend deterministik)
├── docker/
│   ├── caddy/Caddyfile                      # Konfigurasi reverse proxy Caddy (auto-HTTPS & blokir /internal/*)
│   ├── tdlib-base/Dockerfile                # Build C++ TDLib (libtdjson.so) versi tersemat — cukup di-build sekali
│   ├── tdlib-service/Dockerfile             # Image runtime microservice tdlib-service
│   └── web/Dockerfile                       # Multi-stage build Node (Vite) + FrankenPHP 8.4 untuk web/worker/scheduler
├── scripts/
│   └── verify_stage4_deployment.sh          # Script verifikasi kesehatan & keamanan otomatis pasca-deploy
├── docs/
│   ├── runbooks/                            # Runbook operasional deploy & rilis produksi di VPS
│   ├── redesign-concepts/                   # Dokumentasi konsep visual desain UI
│   └── superpowers/                         # Spesifikasi desain arsitektur & rencana implementasi tiap tahap
├── docker-compose.yml                       # Orkestrasi 6 container, 3 jaringan terisolasi, dan 5 volume persisten
├── .env.example                             # Template variabel konfigurasi produksi
└── README.md                                # Dokumentasi produk & teknis utama
```

---

## 9. Kesimpulan

**TeleForwarder (Rajahemat Studio)** bukan sekadar skrip forward otomatis biasa — melainkan **sistem operasi pemasaran Telegram siap pakai** yang menggabungkan tiga keunggulan utama dalam satu paket *self-hosted*:

1. **Efisiensi Tinggi:** Multi-select simpan grup, deteksi otomatis grup *support foto*, join grup massal, hingga penjadwalan 50 slot waktu sekaligus memangkas jam kerja operasional harian secara drastis.
2. **Keamanan Akun Jangka Panjang:** Fitur **Kampanye Multi-Akun** membagi beban grup secara acak pada jam aktif manusia dengan jeda realistis dan *auto-pause* saat Telegram memberi peringatan — melindungi aset akun Anda dari ban massal.
3. **Fondasi Teknis Siap Produksi & Siap Jual:** Dibangun dengan arsitektur modern (Laravel 13 + FrankenPHP, Python FastAPI + TDLib, PostgreSQL 16, Caddy 2, Docker 3-layer network), antarmuka **Telegram Studio** yang elegan, serta didukung **156 automated tests** yang seluruhnya lulus.

Baik digunakan untuk mengakselerasi omzet bisnis Anda sendiri maupun ditawarkan sebagai solusi perangkat lunak *turnkey* kepada klien dan agensi pemasaran, TeleForwarder siap langsung dipasang di VPS Ubuntu dan mulai bekerja dalam hitungan menit.

---

## Lampiran Teknis: Deploy, Update & Testing

<details>
<summary><strong>1. Panduan Cepat Deploy di VPS Ubuntu (22.04 / 24.04 LTS)</strong></summary>

#### a. Siapkan Swap 4 GB, Docker, & Firewall (UFW)
```bash
sudo apt update && sudo apt upgrade -y
sudo apt install -y ca-certificates curl git ufw openssl

if ! swapon --show | grep -q '/swapfile'; then
  sudo fallocate -l 4G /swapfile && sudo chmod 600 /swapfile
  sudo mkswap /swapfile && sudo swapon /swapfile
  echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
fi

curl -fsSL https://get.docker.com | sudo sh
sudo ufw allow OpenSSH && sudo ufw allow 80/tcp && sudo ufw allow 443/tcp
sudo ufw --force enable
```

#### b. Clone & Konfigurasi `.env`
```bash
sudo mkdir -p /opt/rajahemat-promo && cd /opt/rajahemat-promo
git clone https://github.com/kiboy19/TeleForwarder.git && cd TeleForwarder
cp .env.example .env && chmod 600 .env

# Generate kunci acak untuk disalin ke .env
echo "APP_KEY=base64:$(openssl rand -base64 32)"
echo "TDLIB_INTERNAL_TOKEN=$(openssl rand -hex 32)"
echo "TDLIB_WEBHOOK_SECRET=$(openssl rand -hex 32)"
echo "POSTGRES_PASSWORD=$(openssl rand -hex 24)"
```
Lengkapi `.env` (`nano .env`) dengan `TELEGRAM_API_ID`, `TELEGRAM_API_HASH` (dari `my.telegram.org`), `STORE_BOT_USERNAME`, serta mode akses Anda:
- **Domain + HTTPS (Direkomendasikan):** `APP_DOMAIN=promo.domainanda.com`, `APP_URL=https://promo.domainanda.com`, `SESSION_SECURE_COOKIE=true`.
- **Langsung IP VPS (HTTP `:80`):** `APP_URL=http://<IP_VPS>`, `SESSION_SECURE_COOKIE=false`, lalu ubah `docker/caddy/Caddyfile` ke `{ auto_https off }` dan blok `:80 { ... reverse_proxy web:80 }`.

#### c. Build Image TDLib (Sekali Saja, ~10–20 Menit) & Jalankan Stack
```bash
docker build -f docker/tdlib-base/Dockerfile -t rajahemat-tdlib-base:pinned .
docker compose build
docker compose up -d postgres
sleep 5
docker compose run --rm web php artisan migrate --force
docker compose up -d
docker compose exec -it web php artisan rajahemat:create-owner owner@rajahemat.id
```

</details>

<details>
<summary><strong>2. Update Aplikasi & Backup Database</strong></summary>

#### Update dari GitHub (`main`)
```bash
cd /opt/rajahemat-promo/TeleForwarder
git pull origin main
docker compose build tdlib-service web worker scheduler
docker compose run --rm web php artisan migrate --force
docker compose up -d
```

#### Backup & Restore PostgreSQL
```bash
# Backup harian (simpan juga salinan file .env / APP_KEY secara offline!)
docker compose exec -T postgres pg_dump -U "${POSTGRES_USER:-rajahemat}" "${POSTGRES_DB:-rajahemat_promo}" | gzip > "backup_pg_$(date +%F).sql.gz"

# Restore
gunzip -c backup_pg_YYYY-MM-DD.sql.gz | docker compose exec -T postgres psql -U "${POSTGRES_USER:-rajahemat}" "${POSTGRES_DB:-rajahemat_promo}"
```

</details>

<details>
<summary><strong>3. Menjalankan Automated Tests Secara Lokal</strong></summary>

```bash
# Laravel Web (112 tests, 1.435 assertions)
cd apps/web
composer install && npm install && npm run build
php artisan test

# TDLib Microservice (44 tests)
cd ../../services/tdlib-service
python -m venv .venv
# Windows: .\.venv\Scripts\Activate.ps1 | Linux/macOS: source .venv/bin/activate
pip install -r requirements.txt
pytest tests -q
```

</details>

---

### Referensi Dokumentasi Internal
- Runbook deploy produksi: [`docs/runbooks/vps-deploy-and-limited-release.md`](docs/runbooks/vps-deploy-and-limited-release.md)
- Desain sistem utama: [`docs/superpowers/specs/2026-12-01-rajahemat-forward-promo-design.md`](docs/superpowers/specs/2026-12-01-rajahemat-forward-promo-design.md)
- Desain join grup otomatis: [`docs/superpowers/specs/2026-12-02-group-join-by-link-design.md`](docs/superpowers/specs/2026-12-02-group-join-by-link-design.md)
- Desain kampanye multi-akun & anti-spam: [`docs/superpowers/specs/2026-12-03-multi-account-campaign-and-anti-spam-design.md`](docs/superpowers/specs/2026-12-03-multi-account-campaign-and-anti-spam-design.md)
