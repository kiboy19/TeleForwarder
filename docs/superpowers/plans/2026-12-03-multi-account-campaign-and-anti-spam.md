# Kampanye Multi-Akun, Sebar Waktu Jadwal, & Deteksi Dini Jadwal Tertahan Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Menambahkan halaman **Kampanye Multi-Akun** (`/campaigns/create`) dengan matriks grup bersama, pencocokan pesan bot toko lintas akun, pembagian grup acak adil di jam aktif manusia, sebar waktu antar-grup (*staggered schedule*) di `/campaigns/create` dan `/dispatches/create`, peringatan batas aman, serta deteksi otomatis jadwal tertahan (`SCHEDULE_STUCK_IN_TELEGRAM`).

**Architecture:** Seluruh perubahan berada di `apps/web` (Laravel 13 + Blade + Tailwind CSS v4 + Alpine.js) dengan 1 migrasi ringan (menambahkan kolom nullable `scheduled_for_utc` + index di `dispatch_targets`). Kampanye multi-akun tetap menghasilkan record `Dispatch` & `DispatchTarget` standar sehingga 100% terintegrasi dengan antrean worker, webhook TDLib, `/schedules`, `/dispatches`, dan pembatalan yang sudah ada.

**Tech Stack:** PHP 8.4/8.5, Laravel 13, PostgreSQL 16 (prod) / SQLite `:memory:` (tests), Blade, Tailwind CSS v4, Alpine.js, Ramsey UUIDv5, PHP `\Random\Randomizer(Mt19937)`.

**Spec:** `docs/superpowers/specs/2026-12-03-multi-account-campaign-and-anti-spam-design.md`

## Global Constraints

- Tanpa perubahan breaking pada `services/tdlib-service` atau kontrak webhook internal.
- Semua `dispatches.idempotency_key` wajib berupa UUID valid (tipe kolom `uuid` PostgreSQL).
- Semua waktu di database disimpan UTC (`immutable_datetime`); tampilan & input pengguna memakai `config('rajahemat.display_timezone', 'Asia/Jakarta')` (WIB).
- Maksimal 50 jadwal per akun per submit (`MAX_BULK_SCHEDULES = 50`) dan maksimal 150 dispatch per kampanye (`campaign_max_dispatches = 150`).
- Jangan menyentuh `docker/caddy/Caddyfile`.
- Jalankan `php artisan test` dari direktori `apps/web` dan `npm.cmd run build` dari `apps/web`.

## Review Focus

1. **Staggered target melampaui batas 365 hari Telegram:** Saat pengguna menjadwalkan dekat batas 365 hari dengan `stagger_targets = true`, target terakhir bisa melampaui `now + 365 hari` — `DispatchCreator` dan `CampaignCreator` wajib menolak seluruh batch secara atomik dengan error validasi yang jelas. (Diuji di Task 2 & Task 4)
2. **Hari ini sudah melewati `active_end_wib` saat membuat kampanye `1 hari`:** `CampaignScheduleGenerator` tidak boleh menghasilkan jadwal di masa lalu atau crash array kosong; wajib melempar `ValidationException` Bahasa Indonesia yang jelas. (Diuji di Task 3)
3. **Salah satu akun gagal di-fetch TDLib saat `POST /campaigns/match-messages`:** Kegagalan 1 akun tidak boleh menggagalkan pencocokan akun lainnya; respons tetap HTTP 200 dengan pesan error terisolasi per akun bermasalah. (Diuji di Task 4)
4. **Payload `POST /campaigns` dimodifikasi untuk memakai `saved_group_id` milik akun lain atau grup nonaktif:** `CampaignCreator` wajib menolak seluruh kampanye secara atomik tanpa membuat satu pun `Dispatch`. (Diuji di Task 4)
5. **Target `SCHEDULE_STUCK_IN_TELEGRAM` yang sudah terlanjur terbit tepat sebelum tombol Batalkan diklik (`already_missing = true`):** `DispatchCancellationService::cancelTarget()` memicu `reconcile` dan memindahkannya ke `sent` (bukan `cancelled`). (Diuji di Task 1)

---

## File Structure

| File | Aksi | Tanggung Jawab |
| --- | --- | --- |
| `apps/web/database/migrations/2026_12_03_000001_add_scheduled_for_utc_to_dispatch_targets_table.php` | Create | Tambah `scheduled_for_utc` nullable + index `(status, scheduled_for_utc)` pada `dispatch_targets` |
| `apps/web/config/rajahemat.php` | Modify | Tambah config `scheduled_stuck_minutes`, `stagger_default_min_sec`, `stagger_default_max_sec`, `campaign_max_dispatches`, `campaign_max_dispatches_per_account` |
| `apps/web/app/Models/DispatchTarget.php` | Modify | Tambah fillable/cast `scheduled_for_utc`, `effectiveScheduledForUtc()`, `isCancellableScheduled()` |
| `apps/web/app/Jobs/ProcessAccountQueueJob.php` | Modify | Prioritaskan `immediate` lalu `COALESCE(target.scheduled_for_utc, dispatch.scheduled_for_utc) ASC`; pakai `effectiveScheduledForUtc()` |
| `apps/web/app/Http/Controllers/Internal/TdlibWebhookController.php` | Modify | Gunakan `COALESCE(dispatch_targets.scheduled_for_utc, dispatches.scheduled_for_utc)` pada `handleScheduledMessagePublished` |
| `apps/web/app/Console/Commands/ReconcileStaleTargetsCommand.php` | Modify | Filter & urutkan `$dueScheduled` berdasarkan `COALESCE(dispatch_targets.scheduled_for_utc, dispatches.scheduled_for_utc)` |
| `apps/web/app/Services/DispatchReconciler.php` | Modify | Gunakan `effectiveScheduledForUtc()`; transisikan `still_scheduled` lewat `>= scheduled_stuck_minutes` → `needs_check` (`SCHEDULE_STUCK_IN_TELEGRAM`) |
| `apps/web/app/Services/DispatchCancellationService.php` | Modify | Izinkan pembatalan target `needs_check` dengan `error_code === 'SCHEDULE_STUCK_IN_TELEGRAM'` & `scheduled_message_id !== null` |
| `apps/web/app/Http/Controllers/DispatchHistoryController.php` | Modify | Perbarui `$hasCancellable` dan pesan flash `recheck()` untuk `SCHEDULE_STUCK_IN_TELEGRAM` |
| `apps/web/resources/views/schedules/index.blade.php` & `dispatches/show.blade.php` | Modify | Tampilkan jam terbit spesifik target (`H:i:s WIB`) & tombol Batalkan untuk `SCHEDULE_STUCK_IN_TELEGRAM` di `/dispatches/{id}` |
| `apps/web/app/Services/DispatchCreator.php`, `DispatchController.php`, `resources/views/dispatches/create.blade.php` | Modify | Tambah opsi `stagger_targets` (acak urutan + jeda 20–45 dtk/grup) dan peringatan batas aman per hari WIB |
| `apps/web/app/Services/CampaignPlannerService.php` | Create | Matriks grup bersama lintas akun, auto-match pesan bot toko, dan evaluasi peringatan batas aman (termasuk jadwal aktif di DB) |
| `apps/web/app/Services/CampaignScheduleGenerator.php` | Create | Generator slot jam aktif manusia WIB, distribusi grup adil tanpa duplikat per sesi, anti-overlap sesi, staggering detik acak berbasis seed |
| `apps/web/app/Services/CampaignCreator.php` | Create | Validasi ulang penuh, 1× `verifyMessage` per `(account_id, source_message_id)`, insert atomik + UUIDv5 idempoten + dispatch job per akun |
| `apps/web/app/Http/Controllers/CampaignController.php` | Create | Endpoint `create`, `matchMessages`, `preview`, `store` |
| `apps/web/routes/web.php` & `resources/views/layouts/app.blade.php` | Modify | Registrasi 4 route kampanye & menu sidebar **Kampanye Multi-Akun** |
| `apps/web/resources/views/campaigns/create.blade.php` | Create | UI interaktif Kampanye Multi-Akun (Matriks Grup Bersama, Auto-Match Pesan, Jadwal Jam Aktif, Preview + Acak Ulang) |

---

### Task 1: Per-Target `scheduled_for_utc`, Queue Priority, & Deteksi Dini Jadwal Tertahan (`SCHEDULE_STUCK_IN_TELEGRAM`)

**Files:**
- Create: `apps/web/database/migrations/2026_12_03_000001_add_scheduled_for_utc_to_dispatch_targets_table.php`
- Modify: `apps/web/config/rajahemat.php:1-21`
- Modify: `apps/web/app/Models/DispatchTarget.php:9-61`
- Modify: `apps/web/app/Jobs/ProcessAccountQueueJob.php:70-185`
- Modify: `apps/web/app/Http/Controllers/Internal/TdlibWebhookController.php:340-390`
- Modify: `apps/web/app/Console/Commands/ReconcileStaleTargetsCommand.php:39-61`
- Modify: `apps/web/app/Services/DispatchReconciler.php:39-140`
- Modify: `apps/web/app/Services/DispatchCancellationService.php:45-125`
- Modify: `apps/web/app/Http/Controllers/DispatchHistoryController.php:88-113`
- Modify: `apps/web/resources/views/schedules/index.blade.php:44-63`
- Modify: `apps/web/resources/views/dispatches/show.blade.php:84-129`
- Test: `apps/web/tests/Feature/StaggeredScheduleAndStuckDetectionTest.php`

**Interfaces:**
- Produces:
  - `DispatchTarget::$scheduled_for_utc` (`?CarbonImmutable`)
  - `DispatchTarget::effectiveScheduledForUtc(): ?CarbonImmutable`
  - `DispatchTarget::isCancellableScheduled(): bool`
  - Config keys: `rajahemat.scheduled_stuck_minutes` (`15`), `rajahemat.stagger_default_min_sec` (`20`), `rajahemat.stagger_default_max_sec` (`45`), `rajahemat.campaign_max_dispatches` (`150`), `rajahemat.campaign_max_dispatches_per_account` (`50`)

- [ ] **Step 1: Write failing feature tests in `apps/web/tests/Feature/StaggeredScheduleAndStuckDetectionTest.php`**
  Cover:
  1. `test_worker_prioritizes_immediate_then_earliest_per_target_scheduled_time_and_forwards_target_timestamp`
  2. `test_webhook_scheduled_published_matches_staggered_target_beyond_dispatch_base_window`
  3. `test_reconcile_marks_still_scheduled_overdue_over_15_minutes_as_needs_check_and_allows_cancellation_and_already_missing_race`
  4. `test_reconcile_command_skips_staggered_targets_not_yet_due`

- [ ] **Step 2: Run test to verify RED**
  Run: `Push-Location apps/web; php artisan test tests/Feature/StaggeredScheduleAndStuckDetectionTest.php; Pop-Location`
  Expected: FAIL (missing column / old behavior).

- [ ] **Step 3: Implement migration, config, model helpers, worker, webhook, reconciler, cancellation, controller, and views**
  - Add migration `2026_12_03_000001_add_scheduled_for_utc_to_dispatch_targets_table.php`.
  - Add config defaults to `config/rajahemat.php`.
  - Add `effectiveScheduledForUtc()` and `isCancellableScheduled()` (`status === 'scheduled'` OR (`status === 'needs_check' && error_code === 'SCHEDULE_STUCK_IN_TELEGRAM'`)) to `DispatchTarget`.
  - Update `ProcessAccountQueueJob`, `TdlibWebhookController`, `ReconcileStaleTargetsCommand`, `DispatchReconciler`, `DispatchCancellationService`, `DispatchHistoryController`, `schedules/index.blade.php`, `dispatches/show.blade.php`.

- [ ] **Step 4: Run tests to verify GREEN**
  Run: `Push-Location apps/web; php artisan test; Pop-Location`
  Expected: All existing + 4 new tests PASS.

- [ ] **Step 5: Commit**
  `git commit -m "feat(schedule): add per-target scheduled_for_utc, priority claim ordering, and stuck-schedule detection"`

---

### Task 2: Single-Account Staggering & Safe-Limit Warnings on `/dispatches/create`

**Files:**
- Modify: `apps/web/app/Services/DispatchCreator.php:29-240`
- Modify: `apps/web/app/Http/Controllers/DispatchController.php:90-125`
- Modify: `apps/web/resources/views/dispatches/create.blade.php:20-390`
- Test: `apps/web/tests/Feature/DispatchStaggerAndSafetyWarningTest.php`

**Interfaces:**
- Consumes: `DispatchTarget::$scheduled_for_utc`, `config('rajahemat.stagger_default_min_sec')`, `config('rajahemat.stagger_default_max_sec')`
- Produces: `DispatchCreator::createBatch()` accepting optional `stagger_targets` (`bool`, default `false`) + `stagger_min_sec`/`stagger_max_sec`, enforcing 365-day ceiling on staggered targets.

- [ ] **Step 1: Write failing feature tests in `apps/web/tests/Feature/DispatchStaggerAndSafetyWarningTest.php`**
  Cover:
  1. `test_dispatch_creator_staggers_targets_with_20_to_45_sec_gaps_when_enabled`
  2. `test_dispatch_creator_rejects_staggered_targets_exceeding_365_day_telegram_limit`
  3. `test_create_dispatch_page_renders_stagger_checkbox_and_safe_limit_warning_helpers`

- [ ] **Step 2: Run test to verify RED**
  Run: `Push-Location apps/web; php artisan test tests/Feature/DispatchStaggerAndSafetyWarningTest.php; Pop-Location`

- [ ] **Step 3: Implement `stagger_targets` in `DispatchCreator` & `DispatchController`, and update `dispatches/create.blade.php`**
  - In `DispatchCreator::createBatch()`: when `mode === 'scheduled' && !empty($data['stagger_targets']) && $targets->count() > 1`, shuffle `$targets` per schedule slot and assign incremental `+random_int($minSec, $maxSec)` seconds per target; validate last target `<= nowUtc->addDays(365)`; keep `dispatches.scheduled_for_utc` equal to the slot's first target time.
  - In `dispatches/create.blade.php`: add default-checked `stagger_targets` checkbox (`value="1"`) when `mode === 'scheduled'` and `deduplicatedTargets.length > 1`; add non-blocking yellow warning box in Langkah 4 checking per-WIB-day count `> 100`, min gap `< 2 jam`, and subuh `00:00–06:59 WIB`.

- [ ] **Step 4: Run tests to verify GREEN**
  Run: `Push-Location apps/web; php artisan test; Pop-Location`

- [ ] **Step 5: Commit**
  `git commit -m "feat(dispatches): add optional per-target staggered schedule and safe-limit warnings on /dispatches/create"`

---

### Task 3: Shared-Group Matrix & Randomized Human-Hours Schedule Generator

**Files:**
- Create: `apps/web/app/Services/CampaignPlannerService.php`
- Create: `apps/web/app/Services/CampaignScheduleGenerator.php`
- Test: `apps/web/tests/Feature/CampaignScheduleGeneratorTest.php`

**Interfaces:**
- Produces:
  - `CampaignPlannerService::eligibleAccounts(): Collection`
  - `CampaignPlannerService::buildSharedGroupsMatrix(Collection $accounts): array`
  - `CampaignPlannerService::matchMessagesForAccounts(Collection $accounts, string $referenceCaption): array`
  - `CampaignPlannerService::evaluateSafetyWarnings(array $planDispatches, ?CarbonImmutable $nowUtc = null): array`
  - `CampaignScheduleGenerator::generate(Collection $accounts, array $sharedGroups, array $params, ?CarbonImmutable $nowUtc = null): array`

- [ ] **Step 1: Write failing tests in `apps/web/tests/Feature/CampaignScheduleGeneratorTest.php`**
  Cover:
  1. `test_shared_groups_matrix_groups_by_chat_and_topic_across_ready_accounts`
  2. `test_generator_splits_shared_groups_randomly_without_duplicates_per_session_and_rotates_across_sessions`
  3. `test_generator_respects_human_active_hours_anti_overlap_and_deterministic_seed`
  4. `test_generator_throws_validation_error_when_today_has_passed_active_end_and_days_is_1`
  5. `test_safety_warnings_include_existing_db_scheduled_targets_per_wib_day`

- [ ] **Step 2: Run test to verify RED**
  Run: `Push-Location apps/web; php artisan test tests/Feature/CampaignScheduleGeneratorTest.php; Pop-Location`

- [ ] **Step 3: Implement `CampaignPlannerService` and `CampaignScheduleGenerator`**
  Follow exact algorithms in Spec Sections 5.2, 5.3, 5.4, and 6.2 using `\Random\Randomizer(new \Random\Engine\Mt19937($seed))`.

- [ ] **Step 4: Run tests to verify GREEN**
  Run: `Push-Location apps/web; php artisan test tests/Feature/CampaignScheduleGeneratorTest.php; Pop-Location`

- [ ] **Step 5: Commit**
  `git commit -m "feat(campaigns): add shared-group matrix, message matcher, and randomized human-hours schedule generator"`

---

### Task 4: Atomic Multi-Account Campaign Creator & Controller Endpoints

**Files:**
- Create: `apps/web/app/Services/CampaignCreator.php`
- Create: `apps/web/app/Http/Controllers/CampaignController.php`
- Modify: `apps/web/routes/web.php:60-66`
- Test: `apps/web/tests/Feature/CampaignControllerTest.php`

**Interfaces:**
- Consumes: `CampaignPlannerService`, `CampaignScheduleGenerator`, `TdlibClient`, `PreviewStorageService`, `ScheduleTimeValidator`, `ProcessAccountQueueJob`
- Produces:
  - `CampaignCreator::create(array $data): Collection` (collection of `Dispatch`)
  - Routes: `GET /campaigns/create` (`campaigns.create`), `POST /campaigns/match-messages` (`campaigns.match-messages`), `POST /campaigns/preview` (`campaigns.preview`), `POST /campaigns` (`campaigns.store`)

- [ ] **Step 1: Write failing tests in `apps/web/tests/Feature/CampaignControllerTest.php`**
  Cover:
  1. `test_match_messages_auto_matches_by_caption_and_isolates_per_account_tdlib_errors`
  2. `test_preview_endpoint_returns_randomized_sessions_and_warnings`
  3. `test_store_creates_multi_account_staggered_dispatches_atomically_verifies_once_per_source_and_is_idempotent`
  4. `test_store_rejects_cross_account_group_tampering_and_over_365_day_timestamps_atomically`

- [ ] **Step 2: Run test to verify RED**
  Run: `Push-Location apps/web; php artisan test tests/Feature/CampaignControllerTest.php; Pop-Location`

- [ ] **Step 3: Implement `CampaignCreator`, `CampaignController`, and register routes in `routes/web.php`**

- [ ] **Step 4: Run tests to verify GREEN**
  Run: `Push-Location apps/web; php artisan test tests/Feature/CampaignControllerTest.php; Pop-Location`

- [ ] **Step 5: Commit**
  `git commit -m "feat(campaigns): add CampaignCreator, CampaignController endpoints, and atomic multi-account dispatch creation"`

---

### Task 5: Kampanye Multi-Akun UI, Sidebar Menu, & Full Verification

**Files:**
- Create: `apps/web/resources/views/campaigns/create.blade.php`
- Modify: `apps/web/resources/views/layouts/app.blade.php:40-47`
- Modify: `apps/web/tests/Feature/CampaignControllerTest.php` (add GET `/campaigns/create` UI assertions)

**Interfaces:**
- Consumes: `campaigns.create`, `campaigns.match-messages`, `campaigns.preview`, `campaigns.store`, `dispatches.messages`, `previews.draft`

- [ ] **Step 1: Add failing UI test in `apps/web/tests/Feature/CampaignControllerTest.php`**
  Assert `GET /campaigns/create` returns 200 and renders `Kampanye Multi-Akun`, `Grup Bersama`, `Acak Ulang`, and sidebar link on `/accounts`.

- [ ] **Step 2: Run test to verify RED**
  Run: `Push-Location apps/web; php artisan test tests/Feature/CampaignControllerTest.php; Pop-Location`

- [ ] **Step 3: Implement `resources/views/campaigns/create.blade.php` and update `layouts/app.blade.php`**
  - Clean 4-step Alpine.js interface matching Rajahemat emerald/slate Tailwind v4 design:
    - Langkah 1: Pilih akun peserta + pilih pesan acuan dari bot toko → otomatis cocokkan ke akun lain + dropdown ganti pesan per akun.
    - Langkah 2: Matriks Grup Bersama (filter *Semua* / *Grup Bersama ≥2 Akun*, pencarian, checkbox *Pilih Semua*, badge nama akun per grup).
    - Langkah 3: Pengaturan jadwal jam aktif manusia (`1–7 hari`, `09:00–21:00 WIB`, interval `3–4 jam`, maks. grup/akun/sesi opsional, sebar detik `20–45 dtk`) + tombol **Buat Preview Jadwal**.
    - Langkah 4: Preview terstruktur per sesi & per akun + kotak peringatan batas aman + tombol **Acak Ulang** + form **Konfirmasi & Jadwalkan Kampanye**.

- [ ] **Step 4: Run full verification (Laravel tests, Python tests, Vite build)**
  - `Push-Location apps/web; php artisan test; Pop-Location`
  - `services\tdlib-service\.venv\Scripts\pytest.exe services/tdlib-service/tests -q`
  - `Push-Location apps/web; npm.cmd run build; Pop-Location`

- [ ] **Step 5: Commit**
  `git commit -m "feat(campaigns): add Kampanye Multi-Akun UI and sidebar navigation"`

---

## Self-Review Checklist
- **Spec coverage:** Every requirement in Sections 4, 5, 6, and 7 maps directly to Tasks 1–5 (migration, queue priority, webhook/reconciler `COALESCE`, `SCHEDULE_STUCK_IN_TELEGRAM` + cancel, `/dispatches/create` staggering + warnings, shared-group matrix, cross-account message match, human-hours randomized generator + anti-overlap, atomic campaign creator + UUIDv5 idempotency, UI + sidebar).
- **Type consistency:** `effectiveScheduledForUtc()`, `isCancellableScheduled()`, `buildSharedGroupsMatrix()`, `matchMessagesForAccounts()`, `evaluateSafetyWarnings()`, `generate()`, and `create()` signatures match consistently across all 5 tasks.
- **Review Focus:** All 5 edge-case failure modes are pinned to explicit tests in Tasks 1, 2, 3, and 4.
