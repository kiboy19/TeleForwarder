# Desain Fitur: Kampanye Multi-Akun, Sebar Waktu Jadwal, & Deteksi Dini Jadwal Tertahan

**Tanggal:** 2026-12-03  
**Status:** Draft (menunggu persetujuan pemilik)  
**Cakupan:** `apps/web` (Laravel 13 + Blade + Tailwind CSS v4 + Alpine.js) — tanpa perubahan breaking pada `services/tdlib-service`

---

## 1. Latar Belakang & Tujuan (*Intent & Why*)

Pada operasional harian promo Telegram Rajahemat, beberapa akun Telegram (`Bima`, `Ivan`, dll.) rata-rata tergabung di grup LPM yang sama. Pengiriman jadwal massal dari satu akun saja ke puluhan grup pada detik yang persis sama dan interval terlalu rapat (mis. 44 grup setiap 1 jam nonstop) terbukti memicu pembatasan anti-spam Telegram (*"banned from participating in public groups"*). Selain itu, ketika Telegram menahan pesan terjadwal dari akun yang dibatasi, status di dashboard tetap diam di `Terjadwal` berjam-jam tanpa peringatan.

Fitur ini bertujuan untuk:
1. **Memperlihatkan grup bersama lintas akun** dalam satu tampilan terpusat sehingga pemilik tahu grup mana saja yang diikuti bersama oleh akun-akun aktifnya.
2. **Membagi & mengacak grup secara otomatis antar-akun** pada setiap sesi pengiriman agar 1 grup tidak dikirim dobel di sesi yang sama dan beban per akun tetap rendah.
3. **Menyusun jadwal otomatis di jam aktif manusia** (mis. `09:00–21:00 WIB`, interval `3–4 jam`, acak menit) sekaligus **menyebar waktu terbit antar-grup** (`20–45 detik` acak + acak urutan grup) agar tidak terjadi ledakan kirim serentak di satu detik.
4. **Mendeteksi otomatis jadwal yang tertahan >15 menit di Telegram** dan menandainya sebagai `Perlu Dicek` dengan pesan peringatan limit/`@SpamBot`.
5. **Memberi pengingat batas aman** pada halaman buat pengiriman tunggal maupun kampanye multi-akun.

---

## 2. Non-Goals & Anti-Goals

- **Non-goals:**
  - Tidak membuat daemon kampanye berulang otomatis tanpa konfirmasi (setiap rencana jadwal 1–7 hari tetap di-preview dan dikonfirmasi pemilik terlebih dahulu).
  - Tidak mengubah kontrak API internal `services/tdlib-service` (endpoint `forward`, `reconcile`, `listMessages`, dan `verifyMessage` yang sudah ada telah mendukung penuh seluruh kebutuhan ini).
  - Tidak membuat halaman CRUD manajemen kampanye terpisah; semua hasil kampanye menjadi record `Dispatch` & `DispatchTarget` standar sehingga langsung dikelola di halaman **Jadwal** (`/schedules`) dan **Riwayat** (`/dispatches`).
- **Anti-goals:**
  - Tidak boleh mengirim 2 pesan dari 2 akun berbeda ke `(chat_id, topic_id)` yang sama dalam 1 sesi kampanye.
  - Tidak boleh membuat perubahan yang merusak alur `/dispatches/create` (1 akun) atau alur pengiriman langsung (`immediate`).
  - Tidak boleh memecah validasi `idempotency_key` UUID di PostgreSQL maupun memicu double-create saat tombol Konfirmasi diklik dua kali.

---

## 3. Pendekatan yang Dipertimbangkan (*Approaches*)

| Pendekatan | Ringkasan | Trade-off | Keputusan |
| --- | --- | --- | --- |
| **1. Halaman Baru Kampanye Multi-Akun (`/campaigns/create`) di atas mesin `Dispatch`** | Menambah menu sidebar baru **Kampanye Multi-Akun** + 1 kolom `scheduled_for_utc` di `dispatch_targets`. Halaman `/dispatches/create` lama tetap fokus 1 akun (ditambah opsi sebar waktu & warning batas aman). | Menambah 1 halaman & 1 kolom DB; UI tetap bersih, bebas konflik, dan 100% memakai worker/webhook/jadwal/riwayat yang sudah teruji. | **Dipilih (oleh pemilik)** |
| **2. Menggabungkan Multi-Akun ke `/dispatches/create`** | Switch mode `1 Akun` / `Multi-Akun` di dalam form yang ada. | Form terlalu padat dan rawan membingungkan saat kirim cepat 1 akun. | Ditolak |
| **3. Daemon Kampanye Berulang Otomatis Tanpa Konfirmasi** | Scheduler otomatis menjadwalkan ulang promo tiap hari tanpa interaksi. | Risiko spam tinggi bila materi tidak diganti atau akun mulai kena limit; sulit diaudit. | Ditolak |

---

## 4. Arsitektur & Perubahan Data

### 4.1 Migrasi Database (1 Migrasi Ringan)
File: `apps/web/database/migrations/2026_12_03_000001_add_scheduled_for_utc_to_dispatch_targets_table.php`
- Menambahkan kolom nullable `scheduled_for_utc` (`timestampTz`) pada tabel `dispatch_targets`.
- Menambahkan index `(status, scheduled_for_utc)` pada `dispatch_targets` untuk mempercepat query rekonsiliasi.
- Tidak ada tabel baru (`campaigns` tidak diperlukan).

### 4.2 Semantik `effectiveScheduledForUtc()` pada `DispatchTarget`
Tambahkan method pada `App\Models\DispatchTarget`:
```php
public function effectiveScheduledForUtc(): ?CarbonImmutable
{
    return $this->scheduled_for_utc ?? $this->dispatch?->scheduled_for_utc;
}
```
Seluruh komponen runtime yang membaca waktu jadwal target wajib memakai `effectiveScheduledForUtc()` / `COALESCE(dispatch_targets.scheduled_for_utc, dispatches.scheduled_for_utc)`:
1. **`ProcessAccountQueueJob`:**
   - Pengecekan cutoff 15 detik (`SCHEDULE_TIME_PASSED`) menggunakan `$target->effectiveScheduledForUtc()`.
   - Parameter `scheduleDateUtc` ke `TdlibClient::forward()` menggunakan `$target->effectiveScheduledForUtc()->getTimestamp()`.
   - **Urutan Claim Antrean (*Keputusan Desain*):** Mengubah urutan claim dari FIFO murni `dispatch_targets.id` menjadi:
     1. Mode `immediate` didahulukan (`CASE WHEN dispatches.mode = 'immediate' THEN 0 ELSE 1 END ASC`),
     2. Kemudian `COALESCE(dispatch_targets.scheduled_for_utc, dispatches.scheduled_for_utc) ASC` (target terjadwal paling dekat didaftarkan ke Telegram lebih dulu),
     3. Kemudian `dispatch_targets.id ASC`.
     Dengan ini, kampanye 7 hari (ratusan target pending) tidak akan memblokir pengiriman `Kirim Sekarang` atau jadwal mendadak yang dibuat belakangan.
2. **`TdlibWebhookController::handleScheduledMessagePublished()`:**
   - Filter window (`-5 menit` s.d. `+2 menit` dari `$eventTime`) dan `ORDER BY` wajib menggunakan `COALESCE(dispatch_targets.scheduled_for_utc, dispatches.scheduled_for_utc)` (bukan hanya `dispatches.scheduled_for_utc`) agar target yang disebar puluhan menit dari awal sesi tetap cocok dengan webhook Telegram.
3. **`ReconcileStaleTargetsCommand`:**
   - Query `$dueScheduled` wajib menggunakan `WHERE COALESCE(dispatch_targets.scheduled_for_utc, dispatches.scheduled_for_utc) <= ?` (`now - 30 detik`) dan `ORDER BY COALESCE(dispatch_targets.scheduled_for_utc, dispatches.scheduled_for_utc) ASC` agar target yang belum jatuh tempo tidak direkonsiliasi terlalu dini dan target paling lama diprioritaskan.
4. **`DispatchReconciler::reconcile()` & Pembatalan Target Tertahan (*Keputusan Desain*):**
   - `expected_after_utc` wajib menggunakan `$target->effectiveScheduledForUtc()->getTimestamp()`.
   - **Deteksi Dini Jadwal Tertahan (>15 menit):** Jika TDLib mengembalikan `evidence === 'still_scheduled'` **DAN** `nowUtc >= effectiveScheduledForUtc + 15 minutes` (threshold dapat dikonfigurasi via `config('rajahemat.scheduled_stuck_minutes', 15)`):
     - Transisikan target dari `scheduled` → `needs_check`.
     - Set `error_code = 'SCHEDULE_STUCK_IN_TELEGRAM'`.
     - Set `error_message = 'Pesan masih tertahan di jadwal Telegram lebih dari 15 menit setelah waktu kirim. Periksa apakah akun terkena pembatasan (@SpamBot) atau dilarang mengirim di grup ini.'`.
     - Catat `DispatchEvent` (`event_type = 'marked_needs_check'`, `payload_sanitized = ['evidence' => 'still_scheduled_overdue', 'overdue_minutes' => ...]`).
   - **Integrasi Pembatalan & Tampilan:**
     - Halaman **Jadwal** (`/schedules`) tetap hanya menampilkan pengiriman yang memiliki target `pending` / `scheduled` agar target macet (`needs_check`) keluar dari daftar jadwal aktif dan langsung menonjol di **Riwayat** (`/dispatches`).
     - Di `DispatchCancellationService::cancelTarget()` dan `cancelRemaining()` (serta tombol di `/dispatches/{id}`), target berstatus `needs_check` yang memiliki `error_code === 'SCHEDULE_STUCK_IN_TELEGRAM'` dan `scheduled_message_id !== null` **diizinkan untuk dibatalkan langsung ke TDLib** (`needs_check → cancelled`) selain tetap mendukung **Periksa Ulang Telegram** dan **Resolusi Manual**.
     - `DispatchHistoryController::recheck()` menampilkan pesan flash khusus jika hasil `recheck` tetap `SCHEDULE_STUCK_IN_TELEGRAM`.
5. **Tampilan `/schedules` & `/dispatches/{id}`:**
   - Menampilkan jam terbit spesifik target (`H:i:s WIB`) di samping nama grup ketika `$target->scheduled_for_utc` terisi.

---

## 5. Desain Fitur Kampanye Multi-Akun (`/campaigns/create`)

### 5.1 Route Baru (di dalam middleware `auth`)
- `GET /campaigns/create` (`campaigns.create`) — Menampilkan halaman Kampanye Multi-Akun + matriks grup bersama.
- `POST /campaigns/match-messages` (`campaigns.match-messages`) — Mencocokkan pesan promo acuan ke chat bot toko akun-akun lain.
- `POST /campaigns/preview` (`campaigns.preview`) — Menghasilkan rencana jadwal teracak (JSON) untuk dipreview sebelum dikonfirmasi.
- `POST /campaigns` (`campaigns.store`) — Memvalidasi dan mengeksekusi rencana jadwal yang telah dipreview menjadi record `Dispatch` & `DispatchTarget`.

Tambahkan item menu sidebar **Kampanye Multi-Akun** di `layouts/app.blade.php` tepat di bawah **Buat Pengiriman**.

### 5.2 Matriks Grup Bersama (`CampaignPlannerService::buildSharedGroupsMatrix`)
- Mengambil seluruh akun aktif dengan `auth_status = 'ready'`, `is_queue_paused = false`, dan `store_bot_chat_id IS NOT NULL`, beserta `savedGroups` (`is_active = true`).
- Mengelompokkan `savedGroups` lintas akun berdasarkan canonical key `"{chat_id}:" . ($topic_id ?? 0)`.
- Setiap baris grup unik memuat:
  - `group_key`, `chat_id`, `topic_id`, `chat_title`, `topic_title`
  - `members`: daftar `{account_id, account_label, saved_group_id, posting_rules_note}`
- Di UI:
  - Filter cepat: **Semua Grup** | **Grup Bersama (≥2 Akun Terpilih)** + kotak cari nama grup/topik + checkbox **Pilih Semua** (mengikuti filter & akun yang sedang dicentang).
  - Menampilkan badge nama akun pada setiap baris grup (hanya menyoroti akun yang sedang dicentang ikut kampanye).

### 5.3 Pencocokan Pesan Bot Toko Lintas Akun (`POST /campaigns/match-messages`)
Karena `message_id` chat pribadi bot toko berbeda untuk setiap akun Telegram:
1. Pengguna memilih 1 akun acuan dan 1 pesan foto forwardable dari bot toko akun tersebut (memakai endpoint eksisting `GET /dispatches/accounts/{account}/messages`).
2. Aplikasi otomatis memanggil `POST /campaigns/match-messages` berisi `{reference_caption, account_ids[]}` untuk akun peserta lain:
   - Backend memanggil `TdlibClient::listMessages($accountId, $storeBotChatId, 30)` untuk tiap akun peserta lain.
   - Normalisasi caption: `mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text)))`.
   - Mencari pesan terbaru dengan `can_be_forwarded = true`:
     - Prioritas 1: caption ter-normalisasi sama persis (jika caption acuan tidak kosong).
     - Prioritas 2: prefix 80 karakter pertama sama (jika panjang caption ≥ 20 karakter).
     - Jika tidak ada yang cocok (atau caption kosong): status akun tersebut `unmatched` dan UI menampilkan dropdown daftar pesan foto akun tersebut agar pemilik memilih manual.
   - Untuk **setiap akun** (baik yang cocok otomatis maupun manual), UI menyediakan dropdown **"Ganti pesan"** agar pemilik bebas memilih variasi promo berbeda per akun jika diinginkan.
   - Jika salah satu akun peserta error saat mengambil pesan dari TDLib, akun lain tetap dikembalikan hasilnya dan akun bermasalah diberi pesan error spesifik (tidak menggagalkan seluruh request).

### 5.4 Algoritma Generator Jadwal & Distribusi Grup Acak (`CampaignScheduleGenerator`)

#### Parameter Input (dengan Default Aman)
| Parameter | Default | Validasi |
| --- | --- | --- |
| `account_ids[]` | Semua akun siap | Min. 1 akun siap & punya pesan terpilih |
| `group_keys[]` | — | Min. 1 grup yang punya ≥1 akun peserta |
| `start_date_wib` | Hari ini (WIB) | Format `Y-m-d`, tidak lebih awal dari hari ini WIB |
| `days` | `1` | Integer `1..7` |
| `active_start_wib` | `09:00` | Format `H:i` |
| `active_end_wib` | `21:00` | Format `H:i`, minimal 60 menit setelah `active_start_wib` |
| `interval_min_hours` | `3` | Integer `1..12` |
| `interval_max_hours` | `4` | Integer `1..12`, `>= interval_min_hours` |
| `max_groups_per_account_per_session` | `null` (bagi rata semua) | Nullable integer `1..100` |
| `stagger_min_sec` | `20` | Integer `0..300` |
| `stagger_max_sec` | `45` | Integer `0..300`, `>= stagger_min_sec` |
| `seed` | Random integer | Optional integer untuk fitur **Acak Ulang** yang deterministik |

#### Pembentukan Slot Waktu Sesi (WIB → UTC) & Anti-Tumpang-Tindih (*Keputusan Desain*)
Untuk setiap hari `d = 0 .. days-1`:
1. Waktu awal harian: `dayStart = date(d) + active_start_wib + random(5..25 menit)`.
2. Batas akhir harian: `dayEnd = date(d) + active_end_wib`.
3. Estimasi durasi sebar satu sesi: `estimatedSpanSec = max(0, maxGroupsPerAccountEstimate - 1) * stagger_max_sec + 90`.
4. Khusus jika `date(d)` adalah hari ini:
   - Ambang minimal sekarang: `minAllowed = nowWib + 5 menit` (memberi ruang aman pendaftaran ke Telegram agar tidak `SCHEDULE_TIME_PASSED`).
   - Jika `dayEnd < minAllowed`, lewati hari ini (tidak ada slot tersisa di jam aktif hari ini).
   - Jika `dayStart < minAllowed`, geser `cursor` menjadi `minAllowed + random(0..10 menit)` (selama masih `<= dayEnd`).
5. Loop selama `cursor <= dayEnd`:
   - Jika ini **bukan** sesi pertama hari tersebut dan `cursor + estimatedSpanSec > dayEnd`, hentikan penambahan sesi hari ini agar sebaran target terakhir tidak meluber melewati `active_end_wib`. *(Jika sesi pertama hari ini tetap melebihi `dayEnd`, tetap jadwalkan namun tampilkan peringatan di preview).*
   - Bangun penugasan grup & waktu ter-sebar untuk sesi ini, catat `lastTargetWib` (waktu target terakhir di sesi ini).
   - Geser sesi berikutnya ke `max(cursor + random(interval_min_hours * 60 .. interval_max_hours * 60) menit, lastTargetWib + 5 menit)` sehingga **dua sesi berdekatan tidak pernah saling tumpang tindih**.
6. Batas pengaman global: total `Dispatch` (kombinasi sesi × akun) per kampanye maksimal **150** (dan maksimal **50** per akun). Setiap target ter-sebar wajib tetap `<= now + 365 hari` (batas Telegram). Jika tidak ada satu pun slot yang valid (mis. memilih 1 hari hari ini setelah jam `active_end_wib`), kembalikan error validasi yang jelas dalam Bahasa Indonesia.

#### Pembagian & Pengacakan Grup Antar-Akun Per Sesi
Untuk mencegah duplikasi grup di sesi yang sama sekaligus menjaga pemerataan lintas sesi:
1. Pertahankan `groupUsageCount[$groupKey]` (mulai `0`) dan `lastAccountForGroup[$groupKey]` (mulai `null`) di sepanjang sesi.
2. Pada setiap sesi:
   - Inisialisasi `assignedPerAccount[$accountId] = []`.
   - Kelompokkan `group_keys` yang valid menjadi dua tahap:
     - **Tahap 1 — Grup Eksklusif (hanya 1 akun peserta yang tergabung):** urutkan berdasarkan `groupUsageCount` menaik (dengan tie-break acak). Tugaskan ke satu-satunya akun anggotanya selama belum mencapai `max_groups_per_account_per_session` (jika diisi).
     - **Tahap 2 — Grup Bersama (≥2 akun peserta yang tergabung):** urutkan berdasarkan `groupUsageCount` menaik (dengan tie-break acak). Untuk setiap grup:
       - Ambil kandidat akun anggota yang belum mencapai `max_groups_per_account_per_session`.
       - Jika ada kandidat: pilih akun dengan jumlah `count(assignedPerAccount)` paling sedikit di sesi ini; jika seri, prioritaskan akun yang **bukan** `lastAccountForGroup[$groupKey]`, lalu pilih acak di antara yang tersisa.
       - Tambahkan grup ke akun terpilih, naikkan `groupUsageCount[$groupKey]++`, set `lastAccountForGroup[$groupKey] = $chosenAccountId`.
   - **Jaminan:** Setiap `(chat_id, topic_id)` muncul **paling banyak 1 kali** di seluruh akun dalam 1 sesi.
3. **Sebar Detik Antar-Grup (Staggering) per Akun dalam Sesi:**
   - Untuk tiap akun yang mendapat minimal 1 grup pada sesi tersebut:
     - Acak urutan daftar grup miliknya.
     - Offset awal akun: `offsetSec = random(0..90)` detik (agar antar-akun tidak mulai pada detik persis sama).
     - Grup ke-0 mendapat `targetUtc = sessionBaseUtc + offsetSec`.
     - Grup ke-`k` (`k >= 1`) mendapat `targetUtc = prevTargetUtc + random(stagger_min_sec .. stagger_max_sec)` detik.
     - `dispatchScheduledForUtc` = waktu target pertama (`k = 0`).

### 5.5 Eksekusi & Idempotensi Kampanye (`POST /campaigns`)
- Frontend mengirimkan **rencana persis yang ditampilkan di Preview** (daftar `dispatches[]` dengan `telegram_account_id`, `source_message_id`, `source_message_date_utc`, `source_caption`, `photo_file_id`, dan `targets[]` berisi `{saved_group_id, scheduled_for_utc}`) beserta 1 `idempotency_key` (UUID) form.
- Backend (`CampaignCreator::create`) melakukan validasi penuh ulang (tidak pernah percaya mentah pada payload client):
  - Memastikan setiap akun berstatus `ready`, tidak diarsipkan, tidak dijeda, dan memiliki `store_bot_chat_id`.
  - Memastikan setiap `saved_group_id` milik akun tersebut, `is_active = true`, dan tidak ada duplikat `(chat_id, topic_id)` dalam 1 dispatch.
  - Memvalidasi setiap `scheduled_for_utc` target dengan batas Telegram (`>= now + 2 menit`, `<= now + 365 hari`).
  - Memverifikasi `TdlibClient::verifyMessage()` **1 kali per pasangan unik `(account_id, source_message_id)`** dan mempromosikan preview foto (menggunakan draft cache yang sudah ada).
  - Mengurutkan seluruh `dispatches` & `targets` secara menaik menurut `scheduled_for_utc` sebelum insert.
  - Membentuk UUIDv5 deterministik dari `idempotency_key` untuk setiap dispatch (`slot 0 = idempotency_key`, `slot i = uuid5(idempotency_key, "campaign:{i}")`) sehingga sepenuhnya idempoten terhadap klik ganda dan kompatibel tipe `uuid` PostgreSQL.
  - Menyimpan seluruh `Dispatch`, `DispatchTarget`, dan `DispatchEvent` dalam **1 transaksi database atomik**, lalu men-dispatch `ProcessAccountQueueJob::dispatch($accountId)` **1 kali per akun peserta**.
  - Redirect ke `route('schedules.index')` dengan ringkasan jumlah sesi, akun, dan total target yang dijadwalkan.

---

## 6. Peningkatan pada `/dispatches/create` (Pengiriman 1 Akun)

Agar fitur pelindung anti-spam juga berlaku bagi pemilik yang tetap menggunakan halaman pengiriman 1 akun:
1. **Opsi Sebar Waktu Antar-Grup:** Ketika `mode === 'scheduled'` dan jumlah target > 1, tampilkan checkbox (default **tercentang**):
   - *"Sebar waktu kirim antar-grup (acak urutan + jeda 20–45 detik/grup)"* (`stagger_targets = true`).
   - Saat aktif, `DispatchCreator::createBatch()` mengacak urutan target untuk setiap jadwal dan mengisi `dispatch_targets.scheduled_for_utc` dengan jarak acak `20–45 detik` antar-grup (memakai helper staggering yang sama), serta memastikan target terakhir tidak melampaui batas Telegram (`365 hari` dari sekarang). Saat tidak dicentang, perilaku identik seperti sebelumnya (`dispatch_targets.scheduled_for_utc = null`).
2. **Kotak Peringatan Batas Aman — Non-Blocking (*Keputusan Desain*):**
   - Evaluasi dihitung **per hari kalender WIB per akun** (agar kampanye multi-hari 3–7 hari dengan beban harian sehat mis. 60/hari tidak menimbulkan peringatan palsu):
     - Total target terjadwal **pada satu hari WIB untuk satu akun** melebihi **100 pengiriman**, atau
     - Jarak antar-sesi/jadwal pada satu akun kurang dari **2 jam**, atau
     - Terdapat jadwal di jam subuh (**`00:00–06:59 WIB`**).
   - Di `/campaigns/preview` (server-side), perhitungan beban harian per akun **turut menjumlahkan target `pending`/`scheduled` yang sudah aktif di database** pada tanggal WIB yang sama. Di `/dispatches/create` (client-side real-time), evaluasi dihitung dari jadwal yang sedang disusun pada form.

---

## 7. Keputusan yang Ditetapkan Builder / Detail Implementasi

- Pengacakan deterministik berbasis `seed` dapat menggunakan `\Random\Randomizer(new \Random\Engine\Mt19937($seed))` (bawaan PHP 8.4/8.5, tanpa mengubah global `mt_srand`).
- Batas maksimal dispatch per kampanye (`150` total / `50` per akun) dan default parameter (`09:00–21:00`, `3–4 jam`, `20–45 detik`, `scheduled_stuck_minutes = 15`) ditempatkan di `config/rajahemat.php` agar mudah diubah lewat `.env` tanpa ubah kode.
- Pengujian wajib mencakup:
  - Unit & Feature test `CampaignScheduleGenerator` (distribusi adil, tidak ada grup ganda per sesi, rotasi lintas sesi, batas jam aktif & skip jam lewat hari ini, staggering detik acak, determinisme `seed`).
  - Feature test `CampaignController` (`GET /campaigns/create` matriks grup bersama, `POST /campaigns/match-messages`, `POST /campaigns/preview`, `POST /campaigns` atomik + idempoten + validasi ownership/batas waktu).
  - Feature test per-target `scheduled_for_utc` pada `ProcessAccountQueueJob`, `TdlibWebhookController::handleScheduledMessagePublished`, `ReconcileStaleTargetsCommand`, dan `DispatchReconciler` (termasuk transisi `still_scheduled` >15 menit → `needs_check` dengan `SCHEDULE_STUCK_IN_TELEGRAM`).
  - Feature test opsi sebar waktu pada `/dispatches/create`.
