# Dokumen Perencanaan Fitur: Join Grup Telegram Otomatis dari Link

> **Status:** Draft Final untuk Review & Persetujuan Pemilik  
> **Tanggal:** 2026-12-02  
> **Lingkup:** Tambahan Fitur V1.1 di atas arsitektur Rajahemat Forward Promo (`apps/web` + `services/tdlib-service`)

---

## 1. Tujuan & Batasan Fitur

### 1.1 Masalah yang Diselesaikan
Ketika pemilik Rajahemat memiliki daftar puluhan link grup LPM / jual beli baru, memasukkan satu atau beberapa akun Telegram pribadi ke grup-grup tersebut secara manual sangat menyita waktu. Fitur ini menyediakan **satu halaman khusus** agar pemilik cukup menempelkan daftar link grup Telegram (1 link per baris), memilih satu atau beberapa akun Telegram aktif, lalu sistem melakukan proses join secara otomatis di latar belakang dengan jeda anti-ban yang aman.

### 1.2 Keputusan Produk yang Disetujui Pemilik
1. **Multi-Akun Sekaligus (Terisolasi Per Akun):** Pemilik dapat memilih **1 atau beberapa akun Telegram** (`Siap` & tidak dijeda) sekaligus dalam satu batch. Setiap akun tetap menjalankan antrean serialnya sendiri secara terpisah sehingga gangguan di Akun A tidak memengaruhi Akun B.
2. **Hanya Join di Telegram:** Grup yang berhasil diikuti **tidak otomatis** masuk ke menu **Grup Tersimpan** (pemilik tetap memilih secara sadar grup mana yang ingin dijadikan target promosi lewat menu *Grup Tersimpan* -> *Tambah dari Telegram*).
3. **Anti-Ban Konservatif & Aman:**
   - Jeda acak **30–60 detik** antar join sukses per akun (konfigurabel via `.env`).
   - Maksimal **30 link unik per batch**.
   - Auto-cooldown pada `FLOOD_WAIT`, auto-pause pada `PEER_FLOOD` / `SESSION_REVOKED`, dan tidak bentrok dengan antrean forward promo milik akun yang sama.

### 1.3 Non-Goals (Tidak Termasuk)
- Tidak otomatis memasukkan grup ke **Grup Tersimpan** atau memasang Tag.
- Tidak menyelesaikan CAPTCHA bot verifikasi di dalam grup (jika sebuah grup memiliki bot verifikasi setelah join, pemilik menindaklanjuti manual di aplikasi Telegram).
- Tidak mendukung link akun pribadi atau bot (`@orang` / `@bot` akan ditolak sebagai `NOT_A_GROUP`).

---

## 2. Format Link yang Didukung & Aturan Validasi (`TelegramLinkParser`)

Pengguna menempelkan daftar link pada satu kolom `textarea` (**1 link per baris**). Sistem memproses input secara deterministik:

| Jenis Link | Contoh Input Pengguna | Normalisasi Internal | Perilaku Deduplikasi |
| --- | --- | --- | --- |
| **Grup Publik** | `https://t.me/lpm_rajahemat`, `http://telegram.me/lpm_rajahemat/`, `t.me/lpm_rajahemat`, `@lpm_rajahemat` | `https://t.me/lpm_rajahemat` (`link_kind = public_username`) | *Case-insensitive* (`@LPM_A` dan `t.me/lpm_a` dianggap sama) |
| **Undangan Privat (Baru)** | `https://t.me/+AbCdEf123456`, `t.me/+AbCdEf123456` | `https://t.me/+AbCdEf123456` (`link_kind = invite_link`) | *Case-sensitive* (hash base64url Telegram peka huruf besar/kecil) |
| **Undangan Privat (Lama)** | `https://t.me/joinchat/AbCdEf123456` | `https://t.me/joinchat/AbCdEf123456` (`link_kind = invite_link`) | *Case-sensitive* |

**Aturan Validasi:**
- Baris kosong dan spasi awal/akhir diabaikan.
- Link duplikat di dalam satu kiriman otomatis dideduplikasi (hanya diantrekan 1 kali per akun).
- Link yang bukan format Telegram valid (mis. URL website lain, link pesan spesifik `t.me/grup/12345`, atau username < 5 karakter) ditolak dengan pesan validasi yang menyebutkan **nomor baris** bermasalah sebelum batch dibuat.
- Jumlah link unik setelah deduplikasi minimal **1** dan maksimal **30 link** (`RAJAHEMAT_JOIN_MAX_LINKS_PER_BATCH=30`).

---

## 3. Skema Database PostgreSQL

Menambahkan 2 tabel baru yang ringkas dan terhubung ke `telegram_accounts`:

### 3.1 `group_join_batches`
Menyimpan metadata satu kali submit batch join dari halaman **Join Grup**.
- `id` (`BIGSERIAL PRIMARY KEY`)
- `idempotency_key` (`UUID UNIQUE NOT NULL`) — mencegah batch ganda akibat klik berulang.
- `total_links` (`INTEGER NOT NULL`)
- `total_accounts` (`INTEGER NOT NULL`)
- `created_at`, `updated_at` (`TIMESTAMPTZ`)

### 3.2 `group_join_items`
Menyimpan status eksekusi per kombinasi `(batch, akun, link)` secara transparan.
- `id` (`BIGSERIAL PRIMARY KEY`)
- `group_join_batch_id` (`BIGINT NOT NULL REFERENCES group_join_batches(id) ON DELETE CASCADE`)
- `telegram_account_id` (`UUID NOT NULL REFERENCES telegram_accounts(id) ON DELETE CASCADE`)
- `raw_link` (`TEXT NOT NULL`)
- `normalized_link` (`TEXT NOT NULL`)
- `link_kind` (`VARCHAR(24) NOT NULL` — `public_username` | `invite_link`)
- `status` (`VARCHAR(24) NOT NULL` — `pending` | `processing` | `joined` | `already_member` | `join_request_sent` | `failed` | `cancelled`)
- `resolved_chat_id` (`BIGINT NULL`)
- `resolved_chat_title` (`VARCHAR(255) NULL`)
- `attempt_count` (`INTEGER NOT NULL DEFAULT 0`)
- `locked_at` (`TIMESTAMPTZ NULL`)
- `next_retry_at` (`TIMESTAMPTZ NULL`)
- `error_code` (`VARCHAR(64) NULL`)
- `error_message` (`TEXT NULL`)
- `completed_at` (`TIMESTAMPTZ NULL`)
- `created_at`, `updated_at` (`TIMESTAMPTZ`)
- **Constraint & Index:**
  - `UNIQUE (group_join_batch_id, telegram_account_id, normalized_link)`
  - `INDEX (telegram_account_id, status, next_retry_at, id)` untuk klaim serial worker.

**Label Status di Dashboard:**
- `pending` → **Menunggu**
- `processing` → **Memproses**
- `joined` → **Berhasil Join**
- `already_member` → **Sudah Bergabung**
- `join_request_sent` → **Menunggu Persetujuan Admin**
- `failed` → **Gagal**
- `cancelled` → **Dibatalkan**

---

## 4. Kontrak Endpoint Baru pada `tdlib-service` (Python FastAPI)

Menambahkan 1 endpoint internal terproteksi `X-Internal-Token`:

### `POST /accounts/{account_id}/chats/join-link`

**Request JSON:**
```json
{
  "link": "https://t.me/+AbCdEf123456",
  "link_kind": "invite_link"
}
```

**Alur Eksekusi di TDLib (`libtdjson`):**
1. **Jika `link_kind == "invite_link"`:**
   - Panggil `checkChatInviteLink(invite_link=link)`.
   - Jika `chat_id != 0` → akun sudah menjadi anggota grup tersebut → kembalikan `outcome = "already_member"` beserta `chat_id` dan `title` tanpa perlu memanggil `joinChatByInviteLink`.
   - Jika `chat_id == 0` → panggil `joinChatByInviteLink(invite_link=link)`:
     - Sukses → kembalikan `outcome = "joined"`, `chat_id`, `chat_title`.
     - Error `INVITE_REQUEST_SENT` → kembalikan `outcome = "join_request_sent"`, `chat_title` (diambil dari hasil `checkChatInviteLink`).
     - Error `USER_ALREADY_PARTICIPANT` → kembalikan `outcome = "already_member"`.
2. **Jika `link_kind == "public_username"`:**
   - Ambil `username` dari link, panggil `searchPublicChat(username=username)`.
   - Periksa `chat.type.@type`:
     - Jika `chatTypePrivate` atau `chatTypeSecret` → kembalikan `outcome = "failed"`, `error_code = "NOT_A_GROUP"`.
     - Jika `chatTypeSupergroup`: cek `getSupergroup(supergroup_id)` — bila `status.@type` sudah `chatMemberStatusMember` / `Administrator` / `Creator`, kembalikan `outcome = "already_member"`.
     - Jika belum bergabung → panggil `joinChat(chat_id=chat_id)` → kembalikan `outcome = "joined"`, `chat_id`, `chat_title`.
     - Bila `joinChat` mengembalikan `INVITE_REQUEST_SENT` → `outcome = "join_request_sent"`.

**Response JSON (HTTP 200 untuk semua hasil bisnis Telegram):**
```json
{
  "outcome": "joined",
  "chat_id": -1001987654321,
  "chat_title": "LPM Jual Beli Rajahemat",
  "is_forum": false,
  "error_code": null,
  "retry_after_seconds": null,
  "error_detail": null
}
```

**Pemetaan Error Baru di `services/tdlib-service/app/errors.py`:**
`INVITE_REQUEST_SENT`, `USER_ALREADY_PARTICIPANT`, `INVITE_HASH_EXPIRED`, `INVITE_HASH_INVALID`, `INVITE_HASH_EMPTY`, `USERNAME_NOT_OCCUPIED`, `USERNAME_INVALID`, `CHANNELS_TOO_MUCH`, `USERS_TOO_MUCH`, `NOT_A_GROUP`.

---

## 5. Arsitektur Worker Serial, Anti-Ban & Pemulihan Kegagalan

### 5.1 Berbagi Kunci Lock Per Akun (`tg_account:{account_id}`)
`ProcessAccountJoinQueueJob` menggunakan **cache lock yang sama** (`tg_account:{account_id}`, TTL 95 detik) dengan `ProcessAccountQueueJob` (worker forward promo).
- **Manfaat:** Satu akun Telegram tidak pernah mengirim forward dan melakukan join grup di detik yang sama (mencegah lonjakan aktivitas mencurigakan di mata Telegram).
- **Paralel Antar Akun:** Akun A dan Akun B tetap memakai lock berbeda (`tg_account:{id_A}` vs `tg_account:{id_B}`), sehingga keduanya tetap berjalan paralel secara independen.
- Jika lock sedang dipakai oleh job forward, `ProcessAccountJoinQueueJob` otomatis menjadwalkan ulang dirinya dengan `delay(5)`.

### 5.2 Pacing Anti-Ban & Kebijakan Error
- **Setelah hasil sukses (`joined` / `join_request_sent`):** jadwalkan item berikutnya milik akun itu dengan jeda acak **30–60 detik** (`RAJAHEMAT_JOIN_PACING_MIN_SEC=30`, `RAJAHEMAT_JOIN_PACING_MAX_SEC=60`).
- **Setelah `already_member` atau error ringan per-link** (`INVITE_HASH_EXPIRED`, `INVITE_HASH_INVALID`, `USERNAME_NOT_OCCUPIED`, `NOT_A_GROUP`): tidak ada aksi join baru ke server Telegram, tetap beri jeda ringan **5–10 detik** agar panggilan `checkChatInviteLink`/`searchPublicChat` juga tidak memicu rate-limit.
- **`FLOOD_WAIT_X`:** set `telegram_accounts.cooldown_until = now + X + 5s`, kembalikan item ke `pending` dengan `next_retry_at = cooldown_until`, lalu re-dispatch job dengan `delay($cooldownUntil)`.
- **`PEER_FLOOD` / `USER_RESTRICTED` / `SESSION_REVOKED` / `AUTH_KEY_UNREGISTERED`:** tandai item `failed`, set `telegram_accounts.is_queue_paused = true` (+ `auth_status = 'revoked'` untuk sesi dicabut), bekukan sisa item `pending` milik akun tersebut (akun lain tetap berjalan normal!).
- **`CHANNELS_TOO_MUCH`:** batas jumlah grup akun Telegram sudah penuh (~500 grup). Tandai item ini dan seluruh sisa item `pending` akun tersebut pada batch yang sama sebagai `failed` (`CHANNELS_TOO_MUCH`) agar tidak sia-sia mencoba link berikutnya.
- **Integrasi Pemulihan Akun:**
  - `AccountService::resumePausedQueue()` juga men-dispatch `ProcessAccountJoinQueueJob` jika akun masih memiliki `group_join_items` berstatus `pending`.
  - `AccountService::cancelPausedQueue()` juga membatalkan `group_join_items` yang `pending` milik akun tersebut agar tidak ada antrean tersisa yang jalan diam-diam.
  - `ReconcileStaleTargetsCommand` (tiap 2 menit) juga mendeteksi `group_join_items` yang macet di `processing` > 2 menit pasca-restart container → menandainya `failed` (`JOIN_INTERRUPTED`) lalu men-dispatch ulang `ProcessAccountJoinQueueJob` bila masih ada sisa `pending`.

---

## 6. Spesifikasi Antarmuka Pengguna (Halaman `/group-joins`)

Menambahkan item menu **Join Grup** pada sidebar [layouts/app.blade.php](file:///e:/Project/telebot/apps/web/resources/views/layouts/app.blade.php) tepat di bawah **Grup Tersimpan**.

1. **Halaman Utama `/group-joins` (`GroupJoinController::index`):**
   - **Kartu Form "Join Grup Otomatis dari Link":**
     - **Pilih Akun Telegram:** Daftar checkbox semua akun berstatus `Siap` & tidak dijeda + tombol cepat *Pilih Semua* / *Hapus Pilihan*.
     - **Daftar Link Grup (1 link per baris):** `textarea` luas dengan contoh placeholder (`https://t.me/namagrup`, `@namagrup`, `https://t.me/+AbCdEf...`) serta penghitung baris langsung (Alpine.js) yang menampilkan jumlah link terdeteksi dan batas maksimal 30 link.
     - **Info Anti-Ban:** Banner informasi bahwa setiap akun berjalan berurutan dengan jeda acak 30–60 detik antar grup dan grup tidak otomatis masuk ke *Grup Tersimpan*.
     - **Tombol Submit:** **Mulai Join Otomatis** dengan `idempotency_key` UUID tersembunyi + proteksi tombol nonaktif saat submit.
   - **Daftar Riwayat Batch Join Terbaru:** Menampilkan waktu WIB, jumlah akun × jumlah link, dan ringkasan badge status (`Berhasil Join`, `Sudah Bergabung`, `Menunggu Persetujuan`, `Menunggu`, `Gagal`, `Dibatalkan`).
2. **Halaman Detail Batch `/group-joins/{batch}` (`GroupJoinController::show`):**
   - Ringkasan progres keseluruhan + tombol **Batalkan Sisa Menunggu** (`POST /group-joins/{batch}/cancel-pending`) untuk membatalkan semua item `pending` yang belum diproses.
   - Tabel rincian dikelompokkan/difilter per akun: link asal, nama grup hasil resolve, badge status, waktu selesai (WIB), dan penjelasan alasan error dalam bahasa Indonesia yang mudah dipahami.
   - Indikator/tombol **Muat Ulang Status** selama masih ada item berstatus `pending` atau `processing`.

---

## 7. Rencana Pembagian Tahap Implementasi (4 Task TDD)

| Task | Lingkup | Verifikasi |
| --- | --- | --- |
| **Task 1 (`tdlib-service`)** | Pemetaan error join di `errors.py`, schema & endpoint `POST /accounts/{account_id}/chats/join-link` di `schemas.py` & `main.py`, simulasi di `FakeTdBackend`. | Unit test pytest mencakup `invite_link` (`joined`, `already_member`, `join_request_sent`, `INVITE_HASH_EXPIRED`), `public_username` (`joined`, `already_member`, `NOT_A_GROUP`), dan `FLOOD_WAIT`/`CHANNELS_TOO_MUCH`. |
| **Task 2 (Schema, Parser & Client)** | Migrasi `group_join_batches` + `group_join_items`, Model `GroupJoinBatch` & `GroupJoinItem`, `TelegramLinkParser`, `TdlibClient::joinByLink()`, pesan error di `TelegramErrorPolicy`, config & env `RAJAHEMAT_JOIN_*`. | Feature test parsing/validasi/deduplikasi (case-insensitive username vs case-sensitive invite hash, batas 30 link, pesan nomor baris invalid). |
| **Task 3 (Worker Serial & Recovery)** | `ProcessAccountJoinQueueJob` (shared lock `tg_account:{id}`, pacing 30–60s, `FLOOD_WAIT`, `PEER_FLOOD`/`SESSION_REVOKED`, `CHANNELS_TOO_MUCH`), integrasi `AccountService` & `ReconcileStaleTargetsCommand`. | Feature test worker serial, isolasi Akun A vs Akun B, lock contention re-dispatch, cooldown `FLOOD_WAIT`, pause & resume/cancel, crash recovery. |
| **Task 4 (Halaman `/group-joins` & UI)** | `GroupJoinCreator`, `GroupJoinController`, routes, sidebar menu **Join Grup**, Blade views (`group-joins/index.blade.php` & `show.blade.php`), tombol batalkan sisa, Vite build. | Feature test end-to-end form submit, idempotency double-submit, multi-akun creation, cancel pending, render halaman index & detail. |
