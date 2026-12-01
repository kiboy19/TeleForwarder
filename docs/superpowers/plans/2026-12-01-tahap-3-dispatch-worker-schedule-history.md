# Tahap 3: Pengiriman, Worker Serial/Pacing, Jadwal, Pembatalan & Riwayat Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Deliver the complete end-to-end Rajahemat promo forwarding workflow inside `apps/web` — private photo preview caching with TTL cleanup, the 4-step **Buat Pengiriman** wizard with idempotency and immutable target snapshots, the per-account serial queue worker with anti-ban pacing and deterministic Telegram error handling, webhook/scheduler reconciliation, the **Jadwal** cancellation flow (including race-condition handling), and the **Riwayat** page with manual `Perlu Dicek` resolution and failed-target retry.

**Architecture:** Builds directly on the Stage-1 `tdlib-service` HTTP/HMAC contract and the Stage-2 Laravel schema (`dispatches`, `dispatch_targets`, `dispatch_events`, `TargetDeduplicator`, `TdlibClient`, `VerifyTdlibWebhook`). `ProcessAccountQueueJob` serializes execution per `telegram_account_id` via an exclusive atomic cache lock and schedules the next target using Laravel Queue `delay()` (non-blocking anti-ban pacing) so accounts run in parallel while each account sends strictly one group at a time. Status transitions are driven by TDLib webhooks (`TdlibWebhookController`) and backed up by `DispatchReconciler` + a 2-minute scheduler sweep so offline schedules and crash recoveries never falsely report `Terkirim`.

**Tech Stack:** PHP 8.4/8.5, Laravel 13, Blade + Tailwind CSS v4 + Alpine.js (Vite), Laravel Queue (`database` driver in production / `sync`+`Queue::fake()` in tests), PostgreSQL 16 (production) / SQLite `:memory:` (local tests), PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-01-rajahemat-forward-promo-design.md`

> **Scope Note (Multi-Stage Project):** This plan delivers **Tahap 3 (Pengiriman, Jadwal, Pembatalan & Riwayat)** per Spec Section 11, completing all 5 core V1 pages. **Tahap 4** will focus on end-to-end fault/chaos testing, Caddy HTTPS reverse proxy + `/internal/*` external 403 hardening, and limited LPM production release.

## Global Constraints

- Semua waktu di DB disimpan dalam UTC (`TIMESTAMPTZ`); seluruh input dan penayangan jadwal/riwayat di dashboard menggunakan WIB (`Asia/Jakarta`).
- Validasi waktu jadwal: minimal **2 menit** di masa depan saat konfirmasi dan maksimal **365 hari** ke depan. Jika saat worker memproses ternyata `now() >= scheduled_for_utc - 15 detik`, wajib ditandai `failed` (`SCHEDULE_TIME_PASSED`) — **dilarang** mengubahnya menjadi kirim langsung.
- Idempotensi konfirmasi: pengiriman ulang dengan `idempotency_key` yang sama wajib mengembalikan pengiriman yang sudah ada tanpa membuat duplikat.
- Snapshot immutable: perubahan tag/grup setelah konfirmasi tidak boleh menambah atau mengubah daftar `dispatch_targets` pengiriman yang sudah dikonfirmasi.
- Eksekusi worker wajib **maksimal 1 target aktif per akun pada satu waktu** (serial per akun, paralel antar-akun) dengan *pacing* acak (default 3–7 detik untuk `immediate`, 1–3 detik untuk `scheduled`) dan `--tries=1` (tanpa auto-retry buta).
- `sent`, `failed`, dan `cancelled` adalah status terminal pada `dispatch_targets`; **Coba Ulang Target Gagal** selalu membuat `dispatches` baru (`parent_dispatch_id`) khusus untuk target berstatus `failed` saja (UR-09).
- Hilangnya jadwal dari antrean Telegram tanpa bukti pesan terbit yang cocok wajib ditandai **`needs_check` (`Perlu Dicek`)**, bukan `sent`.
- Target `needs_check` tidak di-*auto-retry*; pemilik dapat menekan **Periksa Ulang Telegram** (`history_limit = 100`) atau melakukan **Resolusi Manual** (`owner_resolved` -> `sent` / `cancelled` / `failed`).
- File preview foto disimpan di `storage/app/private/previews/` (di luar `public/`), dilayani hanya lewat route terautentikasi (`Cache-Control: private, max-age=3600`), dan dibersihkan otomatis saat melewati TTL (24 jam draft, 7 hari riwayat).
- Jadwal aktif pada grup yang sudah dinonaktifkan di menu **Grup Tersimpan** wajib tetap tampil di menu **Jadwal** dengan penanda *"Grup Nonaktif"*.

## Review Focus

1. **Double-submit & concurrent confirmation race:** Two concurrent POSTs to `/dispatches` with the same `idempotency_key` must create exactly one `Dispatch` and one set of `DispatchTarget`s without HTTP 500 — pinned in Task 2 (`CreateDispatchTest.php`).
2. **Silent immediate send on expired schedule:** If a scheduled dispatch sits in queue until `scheduled_for_utc - 10s` (or past it), `ProcessAccountQueueJob` must mark it `failed` (`SCHEDULE_TIME_PASSED`) and must NEVER call `TdlibClient::forward()` — pinned in Task 3 (`ProcessAccountQueueJobTest.php`).
3. **Terminal status immutability on out-of-order webhooks:** A delayed `message_send_succeeded` or `scheduled_message_deleted` webhook arriving after a target is already `sent` or `cancelled` must not overwrite its terminal status — pinned in Task 4 (`WebhookAndReconciliationTest.php`).
4. **Cancel vs publish race condition:** Cancelling a `scheduled` target when `tdlib-service` returns `already_missing: true` must invoke `DispatchReconciler`, marking `sent` if proof exists or `needs_check` if inconclusive (never blindly `cancelled`) — pinned in Task 5 (`ScheduleAndCancellationTest.php`).
5. **Retry eligibility enforcement (UR-09):** Attempting to retry a dispatch that contains `sent`, `needs_check`, or `cancelled` targets must strictly include ONLY `failed` targets (and reject the request if no `failed` targets exist) — pinned in Task 6 (`DispatchHistoryAndRetryTest.php`).

---

## File Structure

- `apps/web/config/rajahemat.php` — Add preview TTL and pacing min/max delay config values.
- `apps/web/app/Services/ScheduleTimeValidator.php` — Parses WIB (`Asia/Jakarta`) date+time to UTC and validates `[+2m, +365d]`.
- `apps/web/app/Services/PreviewStorageService.php` — Downloads & caches preview photos in `storage/app/private/previews/`, serves them securely, and prunes expired files.
- `apps/web/app/Console/Commands/PruneExpiredPreviewsCommand.php` — Hourly scheduled cleanup (`rajahemat:prune-previews`).
- `apps/web/app/Http/Controllers/PreviewController.php` — Authenticated private photo streaming (`GET /previews/{account}/{fileId}` & `GET /dispatches/{dispatch}/preview`).
- `apps/web/app/Services/DispatchCreator.php` — Idempotent dispatch creation, source verification, deduplicated target snapshot, event audit, and job dispatch.
- `apps/web/app/Http/Controllers/DispatchController.php` — Wizard `/dispatches/create`, store-bot messages JSON, deduplicated target preview JSON, and `POST /dispatches`.
- `apps/web/resources/views/dispatches/create.blade.php` — 4-step **Buat Pengiriman** wizard with live photo preview, tag deduplication, posting-rule notes, WIB scheduler, and final confirmation card.
- `apps/web/app/Services/TelegramErrorPolicy.php` — Maps TDLib error codes to actionable Indonesian messages and policy categories.
- `apps/web/app/Jobs/ProcessAccountQueueJob.php` — Atomic per-account serial worker with pacing delay, source re-verify, `FLOOD_WAIT`/`PEER_FLOOD`/`SESSION_REVOKED`/`PROTECTED_CONTENT` handling, and `needs_check` fallback.
- `apps/web/app/Services/DispatchReconciler.php` — Reconciles `processing`, `scheduled`, and on-demand `needs_check` targets against `TdlibClient::reconcile()`.
- `apps/web/app/Jobs/ReconcileDispatchTargetJob.php` — Queued reconciliation job triggered by timeouts and external `scheduled_message_deleted` webhooks.
- `apps/web/app/Console/Commands/ReconcileStaleTargetsCommand.php` — 2-minute scheduler sweep (`rajahemat:reconcile-targets`).
- `apps/web/app/Http/Controllers/Internal/TdlibWebhookController.php` — Extended to process `message_send_succeeded`, `message_send_failed`, `scheduled_message_published`, and `scheduled_message_deleted`.
- `apps/web/app/Services/DispatchCancellationService.php` — Atomic cancellation for `pending` (both immediate & scheduled) and `scheduled` targets with race reconciliation.
- `apps/web/app/Http/Controllers/ScheduleController.php` — `/schedules` listing + per-target and batch cancel endpoints.
- `apps/web/resources/views/schedules/index.blade.php` — **Jadwal** page showing WIB times, *"Grup Nonaktif"* warnings, and cancel controls.
- `apps/web/app/Http/Controllers/DispatchHistoryController.php` — `/dispatches`, `/dispatches/{dispatch}`, on-demand `recheck`, manual `resolve` (`owner_resolved`), and `retry` failed targets.
- `apps/web/resources/views/dispatches/index.blade.php` & `dispatches/show.blade.php` — **Riwayat** list & detail pages with event timeline and contextual controls.
- `apps/web/resources/views/layouts/app.blade.php` — Activate all 5 core navigation links.
- `apps/web/routes/web.php` & `apps/web/routes/console.php` — Register Stage-3 routes and schedules.
- `apps/web/tests/Feature/PreviewAndScheduleValidatorTest.php`
- `apps/web/tests/Feature/CreateDispatchTest.php`
- `apps/web/tests/Feature/ProcessAccountQueueJobTest.php`
- `apps/web/tests/Feature/WebhookAndReconciliationTest.php`
- `apps/web/tests/Feature/ScheduleAndCancellationTest.php`
- `apps/web/tests/Feature/DispatchHistoryAndRetryTest.php`

---

### Task 1: Private Photo Preview Storage, TTL Prune Command & WIB Schedule Time Validator

**Files:**
- Modify: `apps/web/config/rajahemat.php`
- Create: `apps/web/app/Services/ScheduleTimeValidator.php`
- Create: `apps/web/app/Services/PreviewStorageService.php`
- Create: `apps/web/app/Console/Commands/PruneExpiredPreviewsCommand.php`
- Create: `apps/web/app/Http/Controllers/PreviewController.php`
- Modify: `apps/web/routes/web.php`
- Modify: `apps/web/routes/console.php`
- Test: `apps/web/tests/Feature/PreviewAndScheduleValidatorTest.php`

**Interfaces:**
- Consumes: `TdlibClient::downloadFile()`, `TelegramAccount`, `Dispatch`.
- Produces:
  - `ScheduleTimeValidator::parseWibToUtc(string $wibDateTime, ?CarbonImmutable $nowUtc = null): CarbonImmutable` (throws `ValidationException` if `< now + 2 min` or `> now + 365 days`)
  - `PreviewStorageService::fetchOrGetDraftPreview(TelegramAccount $account, int $fileId): array{path: string, mime: string}`
  - `PreviewStorageService::promoteForDispatch(TelegramAccount $account, int $fileId, string $dispatchKey): array{path: string, expires_at: CarbonImmutable}`
  - `PreviewStorageService::pruneExpired(): int`
  - Authenticated routes `GET /previews/{account}/{fileId}` & `GET /dispatches/{dispatch}/preview` returning `Cache-Control: private, max-age=3600`.

- [ ] **Step 1: Write the failing test in `apps/web/tests/Feature/PreviewAndScheduleValidatorTest.php`**

```php
<?php

namespace Tests\Feature;

use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\PreviewStorageService;
use App\Services\ScheduleTimeValidator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PreviewAndScheduleValidatorTest extends TestCase
{
    use RefreshDatabase;

    public function test_schedule_validator_converts_wib_to_utc_and_enforces_2min_to_365day_bounds(): void
    {
        $nowUtc = CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC'); // 17:00:00 WIB
        $validator = app(ScheduleTimeValidator::class);

        // Valid: 17:10 WIB -> 10:10 UTC
        $utc = $validator->parseWibToUtc('2026-12-01T17:10', $nowUtc);
        $this->assertSame('2026-12-01 10:10:00', $utc->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $utc->timezoneName);

        // Too soon (< 2 minutes): 17:01 WIB -> ValidationException
        try {
            $validator->parseWibToUtc('2026-12-01T17:01', $nowUtc);
            $this->fail('Expected ValidationException for <2m schedule');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('scheduled_for_wib', $e->errors());
        }

        // Too far (> 365 days): ValidationException
        try {
            $validator->parseWibToUtc('2027-12-03T17:10', $nowUtc);
            $this->fail('Expected ValidationException for >365d schedule');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('scheduled_for_wib', $e->errors());
        }
    }

    public function test_private_preview_requires_auth_caches_in_private_storage_and_prunes_expired(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create();
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'k']);

        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok',
        ]);
        Http::fake([
            'http://tdlib-service:8000/accounts/*/files/55001/download' => Http::response(
                "\xff\xd8\xff\xe0fakejpg",
                200,
                ['Content-Type' => 'image/jpeg']
            ),
        ]);

        // Guests cannot read private previews
        $this->get("/previews/{$acc->id}/55001")->assertRedirect('/login');

        // Authenticated owner receives image with private cache header
        $res = $this->actingAs($owner)->get("/previews/{$acc->id}/55001")->assertOk();
        $this->assertStringContainsString('private', (string) $res->headers->get('Cache-Control'));

        // Expired draft files are pruned by command
        Storage::disk('local')->put('previews/draft/stale.jpg', 'old');
        $staleFull = Storage::disk('local')->path('previews/draft/stale.jpg');
        touch($staleFull, time() - (25 * 3600));

        $this->artisan('rajahemat:prune-previews')->assertExitCode(0);
        $this->assertFalse(Storage::disk('local')->exists('previews/draft/stale.jpg'));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `Set-Location apps/web; php artisan test --filter=PreviewAndScheduleValidatorTest`
Expected: FAIL (`Class "App\Services\ScheduleTimeValidator" not found`)

- [ ] **Step 3: Implement config additions, `ScheduleTimeValidator`, `PreviewStorageService`, `PruneExpiredPreviewsCommand`, and `PreviewController`**

Implement:
- `config/rajahemat.php`: add `preview_draft_ttl_hours` (24), `preview_history_ttl_days` (7), `pacing_immediate_min_sec` (3), `pacing_immediate_max_sec` (7), `pacing_scheduled_min_sec` (1), `pacing_scheduled_max_sec` (3).
- `ScheduleTimeValidator`: parses `Y-m-d\TH:i` or `Y-m-d H:i` in `Asia/Jakarta`, converts to UTC, enforces `>= $nowUtc->addMinutes(2)` and `<= $nowUtc->addDays(365)`.
- `PreviewStorageService`: stores drafts in `Storage::disk('local')` under `previews/draft/{accountId}_{fileId}.jpg` (outside `public/`), promotes to `previews/history/{dispatchKey}.jpg` with `expires_at = now()->addDays(7)`, prunes expired draft files by mtime > draft TTL and expired `dispatches.source_preview_path` rows where `source_preview_expires_at < now()`.
- `PruneExpiredPreviewsCommand` scheduled `->hourly()->withoutOverlapping()` in `routes/console.php`.
- `PreviewController` behind `auth` middleware serving image bytes with `Cache-Control: private, max-age=3600`.

- [ ] **Step 4: Run test to verify it passes**

Run: `Set-Location apps/web; php artisan test --filter=PreviewAndScheduleValidatorTest`
Expected: 2 passed

- [ ] **Step 5: Commit**

```bash
git add apps/web
git commit -m "feat(web): add private photo preview storage, TTL pruner, and WIB schedule validator"
```

---

### Task 2: 4-Step Wizard **Buat Pengiriman** (`/dispatches/create`), Idempotency & Immutable Target Snapshots

**Files:**
- Create: `apps/web/app/Services/DispatchCreator.php`
- Create: `apps/web/app/Http/Controllers/DispatchController.php`
- Create: `apps/web/resources/views/dispatches/create.blade.php`
- Modify: `apps/web/resources/views/layouts/app.blade.php`
- Modify: `apps/web/routes/web.php`
- Test: `apps/web/tests/Feature/CreateDispatchTest.php`

**Interfaces:**
- Consumes: `TdlibClient`, `TargetDeduplicator`, `ScheduleTimeValidator`, `PreviewStorageService`, `ProcessAccountQueueJob` (stubbed in Task 2 if needed or dispatched cleanly).
- Produces:
  - `DispatchCreator::create(TelegramAccount $account, array $payload): Dispatch`
  - Routes: `GET /dispatches/create`, `GET /dispatches/accounts/{account}/messages`, `POST /dispatches/accounts/{account}/preview-targets`, `POST /dispatches`.

- [ ] **Step 1: Write the failing test in `apps/web/tests/Feature/CreateDispatchTest.php`**

```php
<?php

namespace Tests\Feature;

use App\Jobs\ProcessAccountQueueJob;
use App\Models\Dispatch;
use App\Models\SavedGroup;
use App\Models\Tag;
use App\Models\TelegramAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class CreateDispatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_dispatch_snapshots_deduplicated_targets_and_enforces_idempotency(): void
    {
        Queue::fake();
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok',
        ]);

        $owner = User::factory()->create();
        $acc = TelegramAccount::create([
            'label' => 'Akun A',
            'auth_status' => 'ready',
            'store_bot_chat_id' => 777000123456,
            'session_key_encrypted' => 'k',
        ]);

        $g1 = SavedGroup::create([
            'telegram_account_id' => $acc->id,
            'chat_id' => -1001987654321,
            'topic_id' => 4294967296,
            'chat_title' => 'LPM Forum',
            'topic_title' => 'Lapak',
            'is_forum' => true,
            'is_active' => true,
        ]);
        $tag1 = Tag::create(['telegram_account_id' => $acc->id, 'name' => 'Pagi']);
        $tag2 = Tag::create(['telegram_account_id' => $acc->id, 'name' => 'Utama']);
        $g1->tags()->attach([$tag1->id, $tag2->id]);

        Http::fake([
            'http://tdlib-service:8000/accounts/*/chats/777000123456/messages/9001/verify' => Http::response([
                'exists' => true,
                'can_be_forwarded' => true,
                'has_photo' => true,
            ], 200),
            'http://tdlib-service:8000/accounts/*/files/*/download' => Http::response("\xff\xd8\xff", 200),
        ]);

        $idemKey = (string) Str::uuid();
        $payload = [
            'idempotency_key' => $idemKey,
            'telegram_account_id' => $acc->id,
            'source_message_id' => 9001,
            'source_message_date_utc' => 1_800_000_000,
            'source_caption' => 'Promo Diskon 50%',
            'photo_file_id' => 55001,
            'saved_group_ids' => [$g1->id],
            'tag_ids' => [$tag1->id, $tag2->id],
            'mode' => 'immediate',
        ];

        // First submit creates 1 dispatch + 1 deduplicated target + queues ProcessAccountQueueJob
        $res1 = $this->actingAs($owner)->post('/dispatches', $payload)->assertRedirect();
        $dispatch = Dispatch::where('idempotency_key', $idemKey)->firstOrFail();
        $this->assertCount(1, $dispatch->targets);
        $this->assertSame('LPM Forum', $dispatch->targets->first()->target_name_snapshot);
        $this->assertSame('Lapak', $dispatch->targets->first()->topic_name_snapshot);
        Queue::assertPushed(ProcessAccountQueueJob::class, 1);

        // Second submit with same idempotency_key returns existing dispatch without creating duplicate
        $res2 = $this->actingAs($owner)->post('/dispatches', $payload)->assertRedirect();
        $this->assertSame(1, Dispatch::count());
        $this->assertSame($res1->headers->get('Location'), $res2->headers->get('Location'));

        // Adding a new group to tag1 later must NOT modify existing dispatch targets (FR-04)
        $gNew = SavedGroup::create([
            'telegram_account_id' => $acc->id,
            'chat_id' => -1002222222222,
            'chat_title' => 'LPM Baru',
            'is_forum' => false,
            'is_active' => true,
        ]);
        $gNew->tags()->attach($tag1->id);
        $this->assertCount(1, $dispatch->fresh()->targets);
    }

    public function test_create_dispatch_rejects_protected_source_and_paused_account(): void
    {
        Queue::fake();
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok',
        ]);

        $owner = User::factory()->create();
        $acc = TelegramAccount::create([
            'label' => 'Akun A',
            'auth_status' => 'ready',
            'store_bot_chat_id' => 777000123456,
            'session_key_encrypted' => 'k',
        ]);
        $g1 = SavedGroup::create([
            'telegram_account_id' => $acc->id,
            'chat_id' => -1001987654321,
            'chat_title' => 'LPM 1',
            'is_forum' => false,
            'is_active' => true,
        ]);

        Http::fake([
            'http://tdlib-service:8000/accounts/*/chats/777000123456/messages/9002/verify' => Http::response([
                'exists' => true,
                'can_be_forwarded' => false,
                'has_photo' => true,
            ], 200),
        ]);

        $this->actingAs($owner)->post('/dispatches', [
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_message_id' => 9002,
            'source_message_date_utc' => 1_800_000_000,
            'source_caption' => 'Protected',
            'saved_group_ids' => [$g1->id],
            'mode' => 'immediate',
        ])->assertSessionHasErrors('source_message_id');

        $this->assertSame(0, Dispatch::count());
        Queue::assertNothingPushed();
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `Set-Location apps/web; php artisan test --filter=CreateDispatchTest`
Expected: FAIL (404 on `POST /dispatches`)

- [ ] **Step 3: Implement `DispatchCreator`, `DispatchController`, `ProcessAccountQueueJob` stub, `dispatches/create.blade.php`, and nav links**

Implement:
- `DispatchCreator`: checks existing `idempotency_key`, validates account is `ready` & not `is_queue_paused` & not `archived_at` & has `store_bot_chat_id`, calls `TargetDeduplicator::resolve(...)`, calls `TdlibClient::verifyMessage(...)`, validates `scheduled_for_wib` via `ScheduleTimeValidator` when `mode === 'scheduled'`, promotes preview photo if `photo_file_id` given, saves `Dispatch` + `DispatchTarget`s + `DispatchEvent(created)` inside `DB::transaction` (catching `UniqueConstraintViolationException` on `idempotency_key` to return existing row), and dispatches `ProcessAccountQueueJob::dispatch($account->id)`.
- `DispatchController` + `dispatches/create.blade.php` (4-step Alpine.js wizard: choose account -> load & preview store-bot photo messages -> pick groups/tags with live deduplicated summary + posting-rules notes + immediate/scheduled WIB -> confirmation summary with hidden `idempotency_key`).
- Activate **Buat Pengiriman**, **Jadwal**, and **Riwayat** links in `layouts/app.blade.php`.

- [ ] **Step 4: Run test to verify it passes**

Run: `Set-Location apps/web; php artisan test --filter=CreateDispatchTest`
Expected: 2 passed

- [ ] **Step 5: Commit**

```bash
git add apps/web
git commit -m "feat(web): add 4-step dispatch creation wizard, idempotency, and immutable target snapshots"
```

---

### Task 3: Per-Account Serial Worker (`ProcessAccountQueueJob`), Anti-Ban Pacing & Error Policy

**Files:**
- Create: `apps/web/app/Services/TelegramErrorPolicy.php`
- Modify: `apps/web/app/Jobs/ProcessAccountQueueJob.php`
- Test: `apps/web/tests/Feature/ProcessAccountQueueJobTest.php`

**Interfaces:**
- Consumes: `TdlibClient`, `TelegramAccount`, `Dispatch`, `DispatchTarget`, `DispatchEvent`, `ReconcileDispatchTargetJob` (stubbed/created in Task 4).
- Produces:
  - `TelegramErrorPolicy::humanMessage(string $errorCode, ?CarbonImmutable $cooldownUntil = null): string`
  - `ProcessAccountQueueJob(string $accountId)` (`public int $tries = 1; public int $timeout = 90;`) handling serial lock, pacing delay, source verification, `SCHEDULE_TIME_PASSED`, `FLOOD_WAIT`, `PEER_FLOOD`, `SESSION_REVOKED`, `PROTECTED_CONTENT`, per-group failures, and timeout -> `needs_check`.

- [ ] **Step 1: Write the failing test in `apps/web/tests/Feature/ProcessAccountQueueJobTest.php`**

```php
<?php

namespace Tests\Feature;

use App\Jobs\ProcessAccountQueueJob;
use App\Models\Dispatch;
use App\Models\DispatchTarget;
use App\Models\TelegramAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProcessAccountQueueJobTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok',
            'rajahemat.pacing_immediate_min_sec' => 3,
            'rajahemat.pacing_immediate_max_sec' => 5,
            'rajahemat.pacing_scheduled_min_sec' => 1,
            'rajahemat.pacing_scheduled_max_sec' => 2,
        ]);
    }

    private function seedDispatchWithTargets(TelegramAccount $acc, string $mode, ?\Carbon\CarbonInterface $schedUtc, int $count = 2): array
    {
        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 9001,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo',
            'mode' => $mode,
            'scheduled_for_utc' => $schedUtc,
            'confirmed_at' => now()->utc(),
        ]);
        $targets = [];
        for ($i = 1; $i <= $count; $i++) {
            $targets[] = DispatchTarget::create([
                'dispatch_id' => $dispatch->id,
                'chat_id' => -1001000000000 - $i,
                'target_name_snapshot' => "LPM {$i}",
                'status' => 'pending',
            ]);
        }

        return [$dispatch, $targets];
    }

    public function test_flood_wait_sets_cooldown_and_returns_target_to_pending(): void
    {
        Queue::fake();
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'k']);
        [, $targets] = $this->seedDispatchWithTargets($acc, 'immediate', null, 1);

        Http::fake([
            '*/verify' => Http::response(['exists' => true, 'can_be_forwarded' => true, 'has_photo' => true], 200),
            '*/forward' => Http::response([
                'accepted' => false,
                'error_code' => 'FLOOD_WAIT',
                'retry_after_seconds' => 45,
                'error_detail' => 'FLOOD_WAIT_45',
            ], 200),
        ]);

        (new ProcessAccountQueueJob($acc->id))->handle(app(\App\Services\TdlibClient::class), app(\App\Services\TelegramErrorPolicy::class));

        $acc->refresh();
        $t = $targets[0]->fresh();
        $this->assertSame('pending', $t->status);
        $this->assertNotNull($acc->cooldown_until);
        $this->assertNotNull($t->next_retry_at);
        Queue::assertPushed(ProcessAccountQueueJob::class);
    }

    public function test_peer_flood_pauses_account_and_per_group_error_continues_to_next_target(): void
    {
        Queue::fake();
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'k']);
        [, $targets] = $this->seedDispatchWithTargets($acc, 'immediate', null, 2);

        Http::fake([
            '*/verify' => Http::response(['exists' => true, 'can_be_forwarded' => true, 'has_photo' => true], 200),
            '*/forward' => Http::response([
                'accepted' => false,
                'error_code' => 'CHAT_WRITE_FORBIDDEN',
                'error_detail' => 'No permission',
            ], 200),
        ]);

        (new ProcessAccountQueueJob($acc->id))->handle(app(\App\Services\TdlibClient::class), app(\App\Services\TelegramErrorPolicy::class));

        $this->assertSame('failed', $targets[0]->fresh()->status);
        $this->assertSame('CHAT_WRITE_FORBIDDEN', $targets[0]->fresh()->error_code);
        $this->assertSame('pending', $targets[1]->fresh()->status);
        $this->assertFalse($acc->fresh()->is_queue_paused);
        // Queued next target with pacing delay
        Queue::assertPushed(ProcessAccountQueueJob::class);

        // Now simulate PEER_FLOOD on target 2 -> pauses account
        Http::fake([
            '*/verify' => Http::response(['exists' => true, 'can_be_forwarded' => true, 'has_photo' => true], 200),
            '*/forward' => Http::response(['accepted' => false, 'error_code' => 'PEER_FLOOD'], 200),
        ]);
        (new ProcessAccountQueueJob($acc->id))->handle(app(\App\Services\TdlibClient::class), app(\App\Services\TelegramErrorPolicy::class));
        $this->assertTrue($acc->fresh()->is_queue_paused);
        $this->assertSame('peer_flood', $acc->fresh()->pause_reason);
    }

    public function test_expired_schedule_fails_without_calling_forward_and_timeout_marks_needs_check(): void
    {
        Queue::fake();
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'k']);
        [, $schedTargets] = $this->seedDispatchWithTargets($acc, 'scheduled', now()->utc()->subSeconds(5), 1);

        Http::fake();
        (new ProcessAccountQueueJob($acc->id))->handle(app(\App\Services\TdlibClient::class), app(\App\Services\TelegramErrorPolicy::class));
        $this->assertSame('failed', $schedTargets[0]->fresh()->status);
        $this->assertSame('SCHEDULE_TIME_PASSED', $schedTargets[0]->fresh()->error_code);
        Http::assertNothingSent();

        // Connection failure during forward -> needs_check (never auto-retry)
        [, $nowTargets] = $this->seedDispatchWithTargets($acc, 'immediate', null, 1);
        Http::fake([
            '*/verify' => Http::response(['exists' => true, 'can_be_forwarded' => true, 'has_photo' => true], 200),
            '*/forward' => fn () => throw new ConnectionException('Timeout after send'),
        ]);
        (new ProcessAccountQueueJob($acc->id))->handle(app(\App\Services\TdlibClient::class), app(\App\Services\TelegramErrorPolicy::class));
        $this->assertSame('needs_check', $nowTargets[0]->fresh()->status);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `Set-Location apps/web; php artisan test --filter=ProcessAccountQueueJobTest`
Expected: FAIL (`Class "App\Services\TelegramErrorPolicy" not found`)

- [ ] **Step 3: Implement `TelegramErrorPolicy` and full `ProcessAccountQueueJob`**

Implement:
- `TelegramErrorPolicy`: maps every code in Spec Section 8.3 (`FLOOD_WAIT`, `PEER_FLOOD`, `USER_RESTRICTED`, `SESSION_REVOKED`, `AUTH_KEY_UNREGISTERED`, `PROTECTED_CONTENT`, `MESSAGE_NOT_FOUND`, `CHAT_WRITE_FORBIDDEN`, `USER_BANNED_IN_CHANNEL`, `CHANNEL_PRIVATE`, `TOPIC_CLOSED`, `SCHEDULE_TOO_MUCH`, `SCHEDULE_TIME_PASSED`, `TDLIB_UNREACHABLE`) to clear actionable Indonesian messages.
- `ProcessAccountQueueJob`: acquires `Cache::lock("tg_account:{$this->accountId}", 95)`, checks account eligibility & cooldown, claims 1 `pending` target inside `DB::transaction` (`processing`, `locked_at`, `attempt_count++`), enforces `SCHEDULE_TIME_PASSED` (< 15s left), verifies source message (failing remaining `pending` targets in the same dispatch if `PROTECTED_CONTENT` / `MESSAGE_NOT_FOUND`), calls `TdlibClient::forward()`, applies deterministic status/cooldown/pause transitions, logs `dispatch_events`, and dispatches next `ProcessAccountQueueJob` with randomized pacing `delay(...)` if more `pending` targets exist.

- [ ] **Step 4: Run test to verify it passes**

Run: `Set-Location apps/web; php artisan test --filter=ProcessAccountQueueJobTest`
Expected: 3 passed

- [ ] **Step 5: Commit**

```bash
git add apps/web
git commit -m "feat(web): implement serial per-account queue worker, anti-ban pacing, and error policy"
```

---

### Task 4: Message Webhook Events, `DispatchReconciler` & Stale/Offline Scheduler Sweep

**Files:**
- Create: `apps/web/app/Services/DispatchReconciler.php`
- Create: `apps/web/app/Jobs/ReconcileDispatchTargetJob.php`
- Create: `apps/web/app/Console/Commands/ReconcileStaleTargetsCommand.php`
- Modify: `apps/web/app/Http/Controllers/Internal/TdlibWebhookController.php`
- Modify: `apps/web/routes/console.php`
- Test: `apps/web/tests/Feature/WebhookAndReconciliationTest.php`

**Interfaces:**
- Consumes: `TdlibClient::reconcile()`, `TelegramErrorPolicy`, `DispatchTarget`, `DispatchEvent`.
- Produces:
  - `DispatchReconciler::reconcile(DispatchTarget $target, int $historyLimit = 50): DispatchTarget`
  - `ReconcileDispatchTargetJob(int $dispatchTargetId, int $historyLimit = 50)`
  - CLI `php artisan rajahemat:reconcile-targets` scheduled `->everyTwoMinutes()->withoutOverlapping()`
  - `TdlibWebhookController` handling `message_send_succeeded`, `message_send_failed`, `scheduled_message_published`, `scheduled_message_deleted` idempotently while protecting terminal states.

- [ ] **Step 1: Write the failing test in `apps/web/tests/Feature/WebhookAndReconciliationTest.php`**

```php
<?php

namespace Tests\Feature;

use App\Jobs\ReconcileDispatchTargetJob;
use App\Models\Dispatch;
use App\Models\DispatchTarget;
use App\Models\TelegramAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class WebhookAndReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private function postSignedWebhook(array $body): \Illuminate\Testing\TestResponse
    {
        config(['rajahemat.tdlib_webhook_secret' => 'whsec_test']);
        $raw = json_encode($body);
        $ts = (string) time();
        $sig = hash_hmac('sha256', "{$ts}.{$raw}", 'whsec_test');

        return $this->call('POST', '/internal/tdlib/events', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_TIMESTAMP' => $ts,
            'HTTP_X_SIGNATURE_256' => $sig,
        ], $raw);
    }

    public function test_webhooks_update_send_succeeded_and_protect_terminal_states(): void
    {
        Queue::fake();
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'telegram_user_id' => 9001, 'session_key_encrypted' => 'k']);
        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 50,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo',
            'mode' => 'scheduled',
            'scheduled_for_utc' => now()->utc()->addMinutes(10),
            'confirmed_at' => now()->utc(),
        ]);
        $target = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001987654321,
            'target_name_snapshot' => 'LPM 1',
            'status' => 'processing',
            'temp_telegram_message_id' => 500001,
        ]);

        // message_send_succeeded (scheduled) -> status scheduled + server scheduled_message_id
        $this->postSignedWebhook([
            'event' => 'message_send_succeeded',
            'account_id' => $acc->id,
            'payload' => [
                'chat_id' => -1001987654321,
                'old_message_id' => 500001,
                'new_message_id' => 880001,
                'is_scheduled' => true,
            ],
        ])->assertOk();

        $target->refresh();
        $this->assertSame('scheduled', $target->status);
        $this->assertSame(880001, (int) $target->scheduled_message_id);

        // External scheduled_message_deleted must queue ReconcileDispatchTargetJob (NOT mark sent/cancelled directly)
        $this->postSignedWebhook([
            'event' => 'scheduled_message_deleted',
            'account_id' => $acc->id,
            'payload' => ['chat_id' => -1001987654321, 'message_ids' => [880001]],
        ])->assertOk();
        $this->assertSame('scheduled', $target->fresh()->status);
        Queue::assertPushed(ReconcileDispatchTargetJob::class);

        // Terminal status protection: once cancelled, delayed message_send_succeeded must NOT overwrite it
        $target->update(['status' => 'cancelled', 'completed_at' => now()->utc()]);
        $this->postSignedWebhook([
            'event' => 'message_send_succeeded',
            'account_id' => $acc->id,
            'payload' => [
                'chat_id' => -1001987654321,
                'old_message_id' => 500001,
                'new_message_id' => 880099,
                'is_scheduled' => false,
            ],
        ])->assertOk();
        $this->assertSame('cancelled', $target->fresh()->status);
    }

    public function test_reconcile_command_marks_confirmed_sent_vs_inconclusive_needs_check(): void
    {
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok',
        ]);
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'telegram_user_id' => 9001, 'session_key_encrypted' => 'k']);
        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 50,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'PROMO RAJAHEMAT',
            'mode' => 'scheduled',
            'scheduled_for_utc' => now()->utc()->subMinutes(3),
            'confirmed_at' => now()->utc()->subMinutes(10),
        ]);
        $tSent = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001987654321,
            'target_name_snapshot' => 'LPM Sent',
            'status' => 'scheduled',
            'scheduled_message_id' => 7701,
        ]);
        $tMissing = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1002222222222,
            'target_name_snapshot' => 'LPM Busy',
            'status' => 'scheduled',
            'scheduled_message_id' => 7702,
        ]);

        Http::fake([
            '*/reconcile' => function ($req) {
                if ((int) $req['chat_id'] === -1001987654321) {
                    return Http::response(['evidence' => 'confirmed_sent', 'sent_message_id' => 9991], 200);
                }

                return Http::response(['evidence' => 'inconclusive', 'sent_message_id' => null], 200);
            },
        ]);

        $this->artisan('rajahemat:reconcile-targets')->assertExitCode(0);

        $this->assertSame('sent', $tSent->fresh()->status);
        $this->assertSame(9991, (int) $tSent->fresh()->sent_message_id);
        $this->assertSame('needs_check', $tMissing->fresh()->status);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `Set-Location apps/web; php artisan test --filter=WebhookAndReconciliationTest`
Expected: FAIL (`Class "App\Jobs\ReconcileDispatchTargetJob" not found`)

- [ ] **Step 3: Implement `DispatchReconciler`, `ReconcileDispatchTargetJob`, `ReconcileStaleTargetsCommand`, and extend `TdlibWebhookController`**

Implement:
- `DispatchReconciler::reconcile(DispatchTarget $target, int $historyLimit = 50)`: skips terminal targets (`sent`, `cancelled`, `failed`) or non-`ready` accounts; calls `TdlibClient::reconcile(...)`; maps `still_scheduled` -> `scheduled`, `confirmed_sent` -> `sent` (`sent_message_id`, `completed_at`), `inconclusive` -> `needs_check` (with clear Indonesian note); logs `dispatch_events`.
- `ReconcileDispatchTargetJob` and `ReconcileStaleTargetsCommand` (`processing` with `locked_at < now() - 2m`, plus `scheduled` with `dispatch.scheduled_for_utc <= now() - 30s`), scheduled `->everyTwoMinutes()->withoutOverlapping()`.
- Extend `TdlibWebhookController` for `message_send_succeeded`, `message_send_failed`, `scheduled_message_published`, and `scheduled_message_deleted` with strict terminal-state protection.

- [ ] **Step 4: Run test to verify it passes**

Run: `Set-Location apps/web; php artisan test --filter=WebhookAndReconciliationTest`
Expected: 2 passed

- [ ] **Step 5: Commit**

```bash
git add apps/web
git commit -m "feat(web): implement TDLib message webhook handlers and offline reconciliation sweep"
```

---

### Task 5: **Jadwal** Page (`/schedules`) & Per-Target / Batch Cancellation (With Race Handling)

**Files:**
- Create: `apps/web/app/Services/DispatchCancellationService.php`
- Create: `apps/web/app/Http/Controllers/ScheduleController.php`
- Create: `apps/web/resources/views/schedules/index.blade.php`
- Modify: `apps/web/routes/web.php`
- Test: `apps/web/tests/Feature/ScheduleAndCancellationTest.php`

**Interfaces:**
- Consumes: `TdlibClient::cancelScheduled()`, `DispatchReconciler::reconcile()`, `Dispatch`, `DispatchTarget`, `DispatchEvent`.
- Produces:
  - `DispatchCancellationService::cancelTarget(DispatchTarget $target): DispatchTarget`
  - `DispatchCancellationService::cancelRemaining(Dispatch $dispatch): array{cancelled: int, already_sent: int, needs_check: int}`
  - Routes: `GET /schedules`, `POST /targets/{target}/cancel`, `POST /dispatches/{dispatch}/cancel-remaining`.

- [ ] **Step 1: Write the failing test in `apps/web/tests/Feature/ScheduleAndCancellationTest.php`**

```php
<?php

namespace Tests\Feature;

use App\Models\Dispatch;
use App\Models\DispatchTarget;
use App\Models\SavedGroup;
use App\Models\TelegramAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class ScheduleAndCancellationTest extends TestCase
{
    use RefreshDatabase;

    public function test_schedules_page_shows_inactive_group_warning_and_cancels_with_race_reconcile(): void
    {
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok',
        ]);

        $owner = User::factory()->create();
        $acc = TelegramAccount::create(['label' => 'Akun A', 'auth_status' => 'ready', 'telegram_user_id' => 9001, 'session_key_encrypted' => 'k']);
        $inactiveGroup = SavedGroup::create([
            'telegram_account_id' => $acc->id,
            'chat_id' => -1001987654321,
            'chat_title' => 'LPM Dinonaktifkan',
            'is_forum' => false,
            'is_active' => false,
        ]);

        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 101,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo Jadwal',
            'mode' => 'scheduled',
            'scheduled_for_utc' => now()->utc()->addHours(2),
            'confirmed_at' => now()->utc(),
        ]);

        $tCancelOk = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'saved_group_id' => $inactiveGroup->id,
            'chat_id' => -1001987654321,
            'target_name_snapshot' => 'LPM Dinonaktifkan',
            'status' => 'scheduled',
            'scheduled_message_id' => 6001,
        ]);
        $tAlreadySent = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1002222222222,
            'target_name_snapshot' => 'LPM Terlanjur Terkirim',
            'status' => 'scheduled',
            'scheduled_message_id' => 6002,
        ]);

        // Schedules page must still show active schedule even though savedGroup is inactive
        $this->actingAs($owner)->get('/schedules')
            ->assertOk()
            ->assertSee('LPM Dinonaktifkan')
            ->assertSee('Grup Nonaktif');

        Http::fake([
            '*/scheduled/cancel' => function ($req) {
                if ((int) $req['scheduled_message_id'] === 6001) {
                    return Http::response(['cancelled' => true, 'already_missing' => false, 'error_code' => null], 200);
                }

                return Http::response(['cancelled' => false, 'already_missing' => true, 'error_code' => null], 200);
            },
            '*/reconcile' => Http::response(['evidence' => 'confirmed_sent', 'sent_message_id' => 9123], 200),
        ]);

        $this->actingAs($owner)->post("/dispatches/{$dispatch->id}/cancel-remaining")->assertRedirect();

        $this->assertSame('cancelled', $tCancelOk->fresh()->status);
        $this->assertSame('sent', $tAlreadySent->fresh()->status);
        $this->assertSame(9123, (int) $tAlreadySent->fresh()->sent_message_id);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `Set-Location apps/web; php artisan test --filter=ScheduleAndCancellationTest`
Expected: FAIL (404 on `/schedules`)

- [ ] **Step 3: Implement `DispatchCancellationService`, `ScheduleController`, routes, and `schedules/index.blade.php`**

Implement:
- `DispatchCancellationService`: handles atomic `pending -> cancelled` (for both immediate & scheduled modes) and `scheduled` -> `TdlibClient::cancelScheduled()` -> if `cancelled` mark `cancelled`, if `already_missing` call `DispatchReconciler::reconcile($target)` so already-published targets become `sent` and unconfirmed ones become `needs_check`.
- `ScheduleController` & `schedules/index.blade.php`: lists dispatches having at least 1 `scheduled` or (`mode = 'scheduled'` & `pending`) target ordered by `scheduled_for_utc ASC`, displays WIB time (`Asia/Jakarta`), badges *"Grup Nonaktif"* when `$target->savedGroup && ! $target->savedGroup->is_active`, and provides per-target & batch cancel buttons.

- [ ] **Step 4: Run test to verify it passes**

Run: `Set-Location apps/web; php artisan test --filter=ScheduleAndCancellationTest`
Expected: 1 passed

- [ ] **Step 5: Commit**

```bash
git add apps/web
git commit -m "feat(web): add schedules dashboard and per-target/batch cancellation with race reconciliation"
```

---

### Task 6: **Riwayat** (`/dispatches` & `/dispatches/{id}`), On-Demand Recheck, Manual `Perlu Dicek` Resolution & Failed-Target Retry

**Files:**
- Create: `apps/web/app/Http/Controllers/DispatchHistoryController.php`
- Create: `apps/web/resources/views/dispatches/index.blade.php`
- Create: `apps/web/resources/views/dispatches/show.blade.php`
- Modify: `apps/web/routes/web.php`
- Test: `apps/web/tests/Feature/DispatchHistoryAndRetryTest.php`

**Interfaces:**
- Consumes: `DispatchReconciler`, `DispatchCancellationService`, `DispatchCreator`, `ProcessAccountQueueJob`.
- Produces:
  - Routes:
    - `GET /dispatches` (filter by `account_id`, `status`, `date_from_wib`, `date_to_wib`)
    - `GET /dispatches/{dispatch}` (metadata, preview if not expired, target table, event timeline, contextual action buttons)
    - `POST /targets/{target}/recheck` (on-demand reconcile with `history_limit = 100`)
    - `POST /targets/{target}/resolve` (manual owner resolution from `needs_check` -> `sent` | `cancelled` | `failed` logging `owner_resolved`)
    - `POST /dispatches/{dispatch}/retry-failed` (creates a new `Dispatch` with `parent_dispatch_id` strictly for `failed` targets only; rejects if 0 failed targets exist).

- [ ] **Step 1: Write the failing test in `apps/web/tests/Feature/DispatchHistoryAndRetryTest.php`**

```php
<?php

namespace Tests\Feature;

use App\Jobs\ProcessAccountQueueJob;
use App\Models\Dispatch;
use App\Models\DispatchEvent;
use App\Models\DispatchTarget;
use App\Models\TelegramAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class DispatchHistoryAndRetryTest extends TestCase
{
    use RefreshDatabase;

    public function test_manual_resolution_unlocks_retry_and_retry_strictly_targets_failed_only(): void
    {
        Queue::fake();
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok',
        ]);

        $owner = User::factory()->create();
        $acc = TelegramAccount::create([
            'label' => 'Akun A',
            'auth_status' => 'ready',
            'telegram_user_id' => 9001,
            'store_bot_chat_id' => 777000123456,
            'session_key_encrypted' => 'k',
        ]);

        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 301,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo History',
            'mode' => 'immediate',
            'confirmed_at' => now()->utc(),
        ]);

        $tSent = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001111111111,
            'target_name_snapshot' => 'LPM Sukses',
            'status' => 'sent',
            'sent_message_id' => 444,
        ]);
        $tNeedsCheck = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1002222222222,
            'target_name_snapshot' => 'LPM Perlu Dicek',
            'status' => 'needs_check',
        ]);

        // Retry rejected when no confirmed 'failed' targets exist (UR-09)
        $this->actingAs($owner)
            ->post("/dispatches/{$dispatch->id}/retry-failed")
            ->assertSessionHasErrors('retry');

        // On-demand recheck uses history_limit=100
        Http::fake([
            '*/reconcile' => Http::response(['evidence' => 'inconclusive', 'sent_message_id' => null], 200),
            '*/verify' => Http::response(['exists' => true, 'can_be_forwarded' => true, 'has_photo' => true], 200),
        ]);
        $this->actingAs($owner)->post("/targets/{$tNeedsCheck->id}/recheck")->assertRedirect();
        Http::assertSent(fn ($req) => str_contains($req->url(), '/reconcile') && (int) $req['history_limit'] === 100);

        // Owner inspects Telegram and manually marks needs_check -> failed
        $this->actingAs($owner)->post("/targets/{$tNeedsCheck->id}/resolve", [
            'resolution' => 'failed',
            'note' => 'Dicek di grup tidak muncul',
        ])->assertRedirect();

        $this->assertSame('failed', $tNeedsCheck->fresh()->status);
        $this->assertDatabaseHas('dispatch_events', [
            'dispatch_target_id' => $tNeedsCheck->id,
            'event_type' => 'owner_resolved',
            'to_status' => 'failed',
        ]);

        // Retry now succeeds, creating a NEW child dispatch with ONLY the failed target (original untouched)
        $this->actingAs($owner)
            ->post("/dispatches/{$dispatch->id}/retry-failed")
            ->assertRedirect();

        $retryDispatch = Dispatch::where('parent_dispatch_id', $dispatch->id)->firstOrFail();
        $this->assertCount(1, $retryDispatch->targets);
        $this->assertSame(-1002222222222, (int) $retryDispatch->targets->first()->chat_id);
        $this->assertSame('sent', $tSent->fresh()->status);
        Queue::assertPushed(ProcessAccountQueueJob::class, 1);

        // History list and detail pages render cleanly
        $this->actingAs($owner)->get('/dispatches')->assertOk()->assertSee('Promo History');
        $this->actingAs($owner)->get("/dispatches/{$dispatch->id}")->assertOk()->assertSee('LPM Sukses')->assertSee('LPM Perlu Dicek');
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `Set-Location apps/web; php artisan test --filter=DispatchHistoryAndRetryTest`
Expected: FAIL (404 on `/dispatches/{id}/retry-failed`)

- [ ] **Step 3: Implement `DispatchHistoryController`, routes, `dispatches/index.blade.php`, and `dispatches/show.blade.php`**

Implement:
- `DispatchHistoryController`:
  - `index`: filters by `account_id`, `status` (via `whereHas('targets', ...)`), and WIB date range converted to UTC; paginates latest dispatches.
  - `show`: loads `account`, `targets.events`, `targets.savedGroup`, `parentDispatch`; displays Indonesian status badges, WIB timestamps, actionable error explanations, contextual buttons (**Batalkan Sisa Menunggu** for `pending` targets including `immediate` mode, **Periksa Ulang Telegram** + **Resolusi Manual** for `needs_check`, **Coba Ulang Target Gagal** only when `failed` targets exist).
  - `recheck`: calls `DispatchReconciler::reconcile($target, historyLimit: 100)`.
  - `resolve`: validates `$target->status === 'needs_check'` and `resolution in:sent,cancelled,failed`, updates status + `completed_at`, records `DispatchEvent(event_type: 'owner_resolved')`.
  - `retryFailed`: collects strictly `failed` targets from `$dispatch`, verifies account is `ready` & not paused, verifies source message via `TdlibClient::verifyMessage`, creates a new `Dispatch` (`parent_dispatch_id = $dispatch->id`, `mode = 'immediate'`, fresh UUID `idempotency_key`) with snapshots copied from the failed targets, and dispatches `ProcessAccountQueueJob`.

- [ ] **Step 4: Run full Laravel + Python test suites + Vite build**

Run:
- `Push-Location apps/web; php artisan test; npm.cmd run build; Pop-Location`
- `services\tdlib-service\.venv\Scripts\pytest.exe services/tdlib-service/tests -q`
Expected: ALL Laravel tests + ALL 36 Python tests pass, Vite build exits 0.

- [ ] **Step 5: Commit**

```bash
git add apps/web
git commit -m "feat(web): add dispatch history, manual needs_check resolution, and failed-target retry"
```
