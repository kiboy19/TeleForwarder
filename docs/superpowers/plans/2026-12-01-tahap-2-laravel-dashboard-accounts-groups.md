# Tahap 2: Fondasi Dashboard Laravel, Multi-Akun & Grup Tersimpan Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build the private single-owner Laravel + Blade + Tailwind dashboard (`apps/web`), complete PostgreSQL-compatible V1 database schema, authenticated `tdlib-service` HTTP client + HMAC webhook receiver, isolated multi-account management (`/accounts`), and per-account saved groups, forum topics, tags, and target deduplication (`/accounts/{account}/groups`).

**Architecture:** A monolithic Laravel + Blade + Tailwind + Alpine.js application under `apps/web` owns authentication, PostgreSQL persistence, encrypted TDLib session keys, and internal communication with `services/tdlib-service` (built in Tahap 1). Outbound calls to `tdlib-service` authenticate via `X-Internal-Token`, while inbound status updates hit `POST /internal/tdlib/events` verified by HMAC-SHA256 + 60-second timestamp window. Migrations use PostgreSQL-compatible 64-bit integers, UTC timestamps, and expression unique indexes (`COALESCE(topic_id, 0)` and `LOWER(name)`) that also execute natively on SQLite 3.9+ so the entire PHPUnit/Pest test suite runs locally without Docker.

**Tech Stack:** PHP 8.4/8.5 (local PHP 8.5.12 + Composer 2.10.3), Laravel 12/13 (latest stable from Composer), Blade, Tailwind CSS + Alpine.js (via Vite + Node v24), PostgreSQL 16 (production) / SQLite `:memory:` (local tests), PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-01-rajahemat-forward-promo-design.md`

> **Scope Note (Multi-Stage Project):** This plan delivers **Tahap 2 (Fondasi Dashboard Multi-Akun & Grup Tersimpan)** per Spec Section 11, including the complete V1 database schema so Tahap 3 (Wizard Buat Pengiriman, Worker Serial/Pacing, Jadwal, Riwayat) builds directly on top without schema churn. Tahap 4 covers fault/chaos testing, Caddy HTTPS proxy hardening, and limited LPM release.

## Global Constraints

- Dashboard bersifat privat *single-owner*: tidak ada endpoint registrasi publik (`/register` -> 404); akun pemilik dibuat lewat CLI `php artisan rajahemat:create-owner`; login dibatasi *rate limit* 5 percobaan/menit per IP; cookie sesi memakai `Secure` (di produksi HTTPS), `HttpOnly`, dan `SameSite=Lax`.
- Semua ID Telegram (`telegram_user_id`, `chat_id`, `topic_id`, `source_chat_id`, `source_message_id`, `temp_telegram_message_id`, `scheduled_message_id`, `sent_message_id`) wajib disimpan sebagai integer 64-bit signed (`bigInteger`).
- Semua timestamp disimpan dalam UTC; penayangan di Blade dikonversi ke zona `Asia/Jakarta` (WIB).
- Keunikan grup tersimpan wajib mencakup tujuan tanpa topik: `UNIQUE (telegram_account_id, chat_id, COALESCE(topic_id, 0))`.
- Keunikan target dalam satu pengiriman: `UNIQUE (dispatch_id, chat_id, COALESCE(topic_id, 0))`.
- Keunikan tag per akun bersifat *case-insensitive*: `UNIQUE (telegram_account_id, LOWER(name))`.
- `dispatches.idempotency_key` bersifat `UUID UNIQUE`.
- Setiap akun Telegram mendapat 32-byte random key acak yang disimpan terenkripsi (`Crypt`) di `telegram_accounts.session_key_encrypted` dan tidak pernah ditampilkan di view atau dicatat di log.
- OTP (`code`), kata sandi 2FA (`password`), nomor HP penuh, `encryption_key_b64`, dan token internal dilarang masuk log Laravel.
- Gangguan/pencabutan/logout sesi Akun A tidak boleh mengubah status atau sesi Akun B.
- Scheduler bootstrap (`rajahemat:sync-tdlib-clients`) hanya menyambungkan ulang akun dengan `auth_status = 'ready'` dan `archived_at IS NULL` (mengabaikan `disconnected`, `revoked`, dan terarsip).

## Review Focus

1. **Cross-account IDOR on groups and tags:** Submitting a `saved_group_id` or `tag_id` owned by Account B into Account A's edit/toggle/delete or `TargetDeduplicator::resolve()` must be rejected (404) or excluded — pinned in Task 5 (`SavedGroupsAndDeduplicationTest.php`).
2. **Webhook replay & tampered HMAC payload:** Sending a valid HMAC with a timestamp older than 60s, or modifying 1 byte of the JSON body, must return HTTP 401 and leave `telegram_accounts` unchanged — pinned in Task 3 (`TdlibIntegrationTest.php`).
3. **Plaintext encryption key leak:** Raw `session_key_encrypted` in the database must never equal the plaintext base64 key sent to `tdlib-service`, and rendered `/accounts` HTML must never contain the key — pinned in Task 4 (`AccountManagementTest.php`).
4. **Duplicate non-forum group (`topic_id = NULL`):** Saving the same non-forum group twice for the same account must be blocked by both DB expression index and validation/upsert logic without throwing HTTP 500 — pinned in Task 1 (`SchemaConstraintsTest.php`) and Task 5 (`SavedGroupsAndDeduplicationTest.php`).
5. **Auto-reconnect overriding intentional `Putuskan Sementara`:** Running `rajahemat:sync-tdlib-clients` must never call `/connect` for accounts in `disconnected`, `revoked`, or `archived` state — pinned in Task 6 (`SyncTdlibClientsCommandTest.php`).

---

## File Structure

- `apps/web/` — Laravel application root (`composer create-project laravel/laravel apps/web`).
- `apps/web/config/rajahemat.php` — App-specific settings (`tdlib_base_url`, `tdlib_internal_token`, `tdlib_webhook_secret`, `store_bot_username`, `display_timezone = 'Asia/Jakarta'`).
- `apps/web/database/migrations/2026_12_01_000001_create_telegram_accounts_table.php` — `telegram_accounts` table.
- `apps/web/database/migrations/2026_12_01_000002_create_saved_groups_and_tags_tables.php` — `saved_groups`, `tags`, `saved_group_tag` + expression unique indexes.
- `apps/web/database/migrations/2026_12_01_000003_create_dispatches_tables.php` — `dispatches`, `dispatch_targets`, `dispatch_events` + expression unique & operational indexes.
- `apps/web/app/Models/TelegramAccount.php` — UUID primary key, encrypted `session_key_encrypted` cast, scopes (`active`, `readyForBootstrap`), relationships.
- `apps/web/app/Models/SavedGroup.php` — Relationships (`account`, `tags`), `active` scope.
- `apps/web/app/Models/Tag.php` — Relationships (`account`, `savedGroups`).
- `apps/web/app/Models/Dispatch.php`, `DispatchTarget.php`, `DispatchEvent.php` — Models for complete V1 schema (ready for Stage 3).
- `apps/web/app/Console/Commands/CreateOwnerCommand.php` — `php artisan rajahemat:create-owner`.
- `apps/web/app/Console/Commands/SyncTdlibClientsCommand.php` — `php artisan rajahemat:sync-tdlib-clients`.
- `apps/web/app/Http/Controllers/Auth/LoginController.php` — Rate-limited login & logout.
- `apps/web/app/Http/Middleware/VerifyTdlibWebhook.php` — HMAC-SHA256 + 60s replay protection for `/internal/tdlib/events`.
- `apps/web/app/Http/Controllers/Internal/TdlibWebhookController.php` — Processes `auth_state_changed` (and stubs Stage-3 message event hooks cleanly).
- `apps/web/app/Services/TdlibClient.php` — Authenticated HTTP client for `services/tdlib-service` with secret-safe error handling.
- `apps/web/app/Services/AccountService.php` — Multi-account lifecycle (create, login wizard steps, disconnect, reconnect, logout, archive, resolve store bot, pause/resume/cancel pending queue).
- `apps/web/app/Services/TargetDeduplicator.php` — Deduplicates active saved groups across individual selections + overlapping tags per `(chat_id, topic_id)`.
- `apps/web/app/Http/Controllers/AccountController.php` — `/accounts` CRUD & auth wizard routes.
- `apps/web/app/Http/Controllers/SavedGroupController.php` — `/accounts/{account}/groups` sync, topics, save, edit, toggle active.
- `apps/web/app/Http/Controllers/TagController.php` — Per-account tag create/delete and group tagging.
- `apps/web/resources/views/layouts/app.blade.php` & `layouts/guest.blade.php` — Responsive Blade + Tailwind + Alpine.js dashboard shell (5 core menu links + WIB helper).
- `apps/web/resources/views/auth/login.blade.php` — Private owner login page.
- `apps/web/resources/views/accounts/index.blade.php` & `accounts/wizard.blade.php` — Multi-account dashboard cards & stepped OTP/2FA login UI.
- `apps/web/resources/views/groups/index.blade.php` — Saved groups, Telegram sync picker, forum topic selector, tags, posting rules note, active toggle.
- `docker/web/Dockerfile` — Production PHP 8.4 + `pdo_pgsql` + Composer + Vite build container.
- `docker-compose.yml` — Updated to include `web`, `worker`, and `scheduler` on `internal_net`.
- `apps/web/tests/Feature/SchemaConstraintsTest.php`
- `apps/web/tests/Feature/PrivateAuthTest.php`
- `apps/web/tests/Feature/TdlibIntegrationTest.php`
- `apps/web/tests/Feature/AccountManagementTest.php`
- `apps/web/tests/Feature/SavedGroupsAndDeduplicationTest.php`
- `apps/web/tests/Feature/SyncTdlibClientsCommandTest.php`

---

### Task 1: Laravel Scaffold (`apps/web`), Config `rajahemat`, & Complete V1 Schema Migrations

**Files:**
- Create: `apps/web/` (via `composer create-project laravel/laravel apps/web`)
- Create: `apps/web/config/rajahemat.php`
- Create: `apps/web/database/migrations/2026_12_01_000001_create_telegram_accounts_table.php`
- Create: `apps/web/database/migrations/2026_12_01_000002_create_saved_groups_and_tags_tables.php`
- Create: `apps/web/database/migrations/2026_12_01_000003_create_dispatches_tables.php`
- Create: `apps/web/app/Models/TelegramAccount.php`
- Create: `apps/web/app/Models/SavedGroup.php`
- Create: `apps/web/app/Models/Tag.php`
- Create: `apps/web/app/Models/Dispatch.php`
- Create: `apps/web/app/Models/DispatchTarget.php`
- Create: `apps/web/app/Models/DispatchEvent.php`
- Test: `apps/web/tests/Feature/SchemaConstraintsTest.php`

**Interfaces:**
- Consumes: `docs/superpowers/specs/2026-12-01-rajahemat-forward-promo-design.md` Section 6.
- Produces:
  - Config `config('rajahemat.*')` (`tdlib_base_url`, `tdlib_internal_token`, `tdlib_webhook_secret`, `store_bot_username`, `display_timezone`)
  - Eloquent models: `TelegramAccount` (UUID `id`, `HasUuids`, `session_key_encrypted` encrypted cast), `SavedGroup`, `Tag`, `Dispatch`, `DispatchTarget`, `DispatchEvent`
  - Expression unique constraints verified on both SQLite & PostgreSQL syntax.

- [ ] **Step 1: Scaffold Laravel app in `apps/web` and configure SQLite `:memory:` in `apps/web/phpunit.xml`**

Run `composer create-project laravel/laravel apps/web --no-interaction`, ensure `apps/web/phpunit.xml` uses `DB_CONNECTION=sqlite` and `DB_DATABASE=:memory:`, and create `apps/web/config/rajahemat.php`.

- [ ] **Step 2: Write the failing test in `apps/web/tests/Feature/SchemaConstraintsTest.php`**

```php
<?php

namespace Tests\Feature;

use App\Models\Dispatch;
use App\Models\DispatchTarget;
use App\Models\SavedGroup;
use App\Models\Tag;
use App\Models\TelegramAccount;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SchemaConstraintsTest extends TestCase
{
    use RefreshDatabase;

    public function test_saved_groups_enforces_uniqueness_for_null_topic_and_64bit_ids(): void
    {
        $account = TelegramAccount::create([
            'label' => 'Akun Promo A',
            'auth_status' => 'ready',
            'session_key_encrypted' => 'base64-key-a',
        ]);

        $group = SavedGroup::create([
            'telegram_account_id' => $account->id,
            'chat_id' => -1001987654321,
            'topic_id' => null,
            'chat_title' => 'LPM Utama',
            'is_forum' => false,
            'is_active' => true,
        ]);

        $this->assertSame(-1001987654321, (int) $group->fresh()->chat_id);

        // Same account, same chat, null topic_id must fail unique expression index
        $this->expectException(QueryException::class);
        SavedGroup::create([
            'telegram_account_id' => $account->id,
            'chat_id' => -1001987654321,
            'topic_id' => null,
            'chat_title' => 'LPM Utama Duplikat',
            'is_forum' => false,
            'is_active' => true,
        ]);
    }

    public function test_tags_are_case_insensitive_unique_per_account_only(): void
    {
        $accA = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'k1']);
        $accB = TelegramAccount::create(['label' => 'B', 'auth_status' => 'ready', 'session_key_encrypted' => 'k2']);

        Tag::create(['telegram_account_id' => $accA->id, 'name' => 'LPM Pagi']);
        // Same tag name on Account B is allowed
        $tagB = Tag::create(['telegram_account_id' => $accB->id, 'name' => 'lpm pagi']);
        $this->assertNotNull($tagB->id);

        // Different casing on same Account A must fail
        $this->expectException(QueryException::class);
        Tag::create(['telegram_account_id' => $accA->id, 'name' => 'lpm pagi']);
    }

    public function test_dispatch_targets_enforces_unique_chat_topic_and_dispatch_idempotency(): void
    {
        $account = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'k1']);
        $key = (string) Str::uuid();

        $dispatch = Dispatch::create([
            'idempotency_key' => $key,
            'telegram_account_id' => $account->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 900719925474099,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo',
            'mode' => 'immediate',
            'confirmed_at' => now()->utc(),
        ]);

        DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001987654321,
            'topic_id' => null,
            'target_name_snapshot' => 'LPM 1',
            'status' => 'pending',
        ]);

        $this->expectException(QueryException::class);
        DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001987654321,
            'topic_id' => null,
            'target_name_snapshot' => 'LPM 1 Duplikat',
            'status' => 'pending',
        ]);
    }
}
```

- [ ] **Step 3: Run test to verify it fails**

Run: `php apps/web/artisan test --filter=SchemaConstraintsTest`
Expected: FAIL with `Class "App\Models\TelegramAccount" not found`

- [ ] **Step 4: Implement migrations and Eloquent models**

Implement:
- `2026_12_01_000001_create_telegram_accounts_table.php`: `uuid('id')->primary()`, `label`, `phone_number_masked` (nullable), `bigInteger('telegram_user_id')->nullable()->unique()`, `username` (nullable), `bigInteger('store_bot_chat_id')->nullable()`, `store_bot_username` (nullable), `auth_status` (default `'disconnected'`), `text('session_key_encrypted')`, `timestampTz('cooldown_until')->nullable()`, `boolean('is_queue_paused')->default(false)`, `pause_reason` (nullable), `last_error_code` (nullable), `text('last_error_message')->nullable()`, `timestampTz('last_connected_at')->nullable()`, `timestampTz('archived_at')->nullable()`, timestamps.
- `2026_12_01_000002_create_saved_groups_and_tags_tables.php`: `saved_groups`, `tags`, `saved_group_tag`, plus `DB::statement('CREATE UNIQUE INDEX uq_saved_groups_account_chat_topic ON saved_groups (telegram_account_id, chat_id, COALESCE(topic_id, 0))')` and `DB::statement('CREATE UNIQUE INDEX uq_tags_account_name ON tags (telegram_account_id, LOWER(name))')`.
- `2026_12_01_000003_create_dispatches_tables.php`: `dispatches` (with `uuid('idempotency_key')->unique()`, `parent_dispatch_id` self-FK nullable), `dispatch_targets` (with `saved_group_id` nullable `nullOnDelete()`, `UNIQUE (dispatch_id, chat_id, COALESCE(topic_id, 0))`, plus operational indexes from Spec Section 6.2), and `dispatch_events` (`jsonb` on `pgsql` / `json` on `sqlite`).
- Models `TelegramAccount` (`use HasUuids;`, `'session_key_encrypted' => 'encrypted'`), `SavedGroup`, `Tag`, `Dispatch`, `DispatchTarget`, `DispatchEvent`.

- [ ] **Step 5: Run test to verify it passes**

Run: `php apps/web/artisan test --filter=SchemaConstraintsTest`
Expected: 3 passed

- [ ] **Step 6: Commit**

```bash
git add apps/web
git commit -m "feat(web): scaffold Laravel dashboard and add complete V1 database schema and models"
```

---

### Task 2: Private Single-Owner Auth, Owner CLI Command & Blade/Tailwind Shell

**Files:**
- Create: `apps/web/app/Console/Commands/CreateOwnerCommand.php`
- Create: `apps/web/app/Http/Controllers/Auth/LoginController.php`
- Create: `apps/web/resources/views/layouts/guest.blade.php`
- Create: `apps/web/resources/views/layouts/app.blade.php`
- Create: `apps/web/resources/views/auth/login.blade.php`
- Modify: `apps/web/routes/web.php`
- Modify: `apps/web/config/session.php`
- Test: `apps/web/tests/Feature/PrivateAuthTest.php`

**Interfaces:**
- Consumes: `User` model, Laravel `Auth` & `RateLimiter`.
- Produces:
  - CLI `php artisan rajahemat:create-owner {email} {--name=Pemilik Rajahemat} {--password=}`
  - Routes: `GET /login`, `POST /login` (throttled 5/min per IP), `POST /logout`, authenticated home redirect `/` -> `/accounts`
  - Blade layouts `layouts.guest` and `layouts.app` (sidebar with 5 links: Akun, Grup Tersimpan, Buat Pengiriman, Jadwal, Riwayat).

- [ ] **Step 1: Write the failing test in `apps/web/tests/Feature/PrivateAuthTest.php`**

```php
<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PrivateAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_registration_route_does_not_exist_and_guests_redirect_to_login(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/register', ['email' => 'x@example.com', 'password' => 'secret123'])->assertNotFound();
        $this->get('/accounts')->assertRedirect('/login');
    }

    public function test_create_owner_command_and_login_logout_flow(): void
    {
        $this->artisan('rajahemat:create-owner', [
            'email' => 'owner@rajahemat.id',
            '--password' => 'StrongPass123!',
        ])->assertExitCode(0);

        $this->assertDatabaseHas('users', ['email' => 'owner@rajahemat.id']);

        $this->post('/login', [
            'email' => 'owner@rajahemat.id',
            'password' => 'StrongPass123!',
        ])->assertRedirect('/accounts');

        $this->assertAuthenticatedAs(User::where('email', 'owner@rajahemat.id')->first());

        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_login_is_rate_limited_after_five_attempts_per_minute(): void
    {
        User::factory()->create([
            'email' => 'owner@rajahemat.id',
            'password' => bcrypt('StrongPass123!'),
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', [
                'email' => 'owner@rajahemat.id',
                'password' => 'wrong-password',
            ])->assertSessionHasErrors('email');
        }

        $this->post('/login', [
            'email' => 'owner@rajahemat.id',
            'password' => 'wrong-password',
        ])->assertStatus(429);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php apps/web/artisan test --filter=PrivateAuthTest`
Expected: FAIL (`Command "rajahemat:create-owner" is not defined` / route `/login` not defined)

- [ ] **Step 3: Implement `CreateOwnerCommand`, `LoginController`, routes, and Blade layouts**

Implement:
- `CreateOwnerCommand`: creates or updates the owner user with hashed password (validates email & min 10-char password; prompts interactively if `--password` omitted).
- `LoginController`: `show()`, `store()` with `RateLimiter` key `login:<ip>` (max 5 attempts / 60s -> HTTP 429; clears on success, regenerates session), `destroy()` invalidating session & regenerating CSRF token.
- `config/session.php`: ensure `http_only => true`, `same_site => 'lax'`, `secure => env('SESSION_SECURE_COOKIE', null)`.
- `layouts/guest.blade.php`, `layouts/app.blade.php` (Tailwind CSS via Vite + Alpine.js CDN/npm minimal, responsive mobile drawer, clean operational nav for 5 core menus), and `auth/login.blade.php`.
- Placeholder authenticated `/accounts` route (to be replaced by `AccountController` in Task 4) so login redirect passes cleanly.

- [ ] **Step 4: Run test to verify it passes**

Run: `php apps/web/artisan test --filter=PrivateAuthTest`
Expected: 3 passed

- [ ] **Step 5: Commit**

```bash
git add apps/web
git commit -m "feat(web): add private single-owner auth, owner CLI command, and Blade dashboard layout"
```

---

### Task 3: `TdlibClient` (Internal HTTP) & HMAC Webhook Receiver (`/internal/tdlib/events`)

**Files:**
- Create: `apps/web/app/Exceptions/TdlibServiceException.php`
- Create: `apps/web/app/Services/TdlibClient.php`
- Create: `apps/web/app/Http/Middleware/VerifyTdlibWebhook.php`
- Create: `apps/web/app/Http/Controllers/Internal/TdlibWebhookController.php`
- Modify: `apps/web/routes/web.php` (or `routes/api.php` / `bootstrap/app.php` excluding `/internal/tdlib/events` from CSRF)
- Test: `apps/web/tests/Feature/TdlibIntegrationTest.php`

**Interfaces:**
- Consumes: `config('rajahemat.*')`, `TelegramAccount`, `DispatchTarget`.
- Produces:
  - `TdlibClient` methods matching `services/tdlib-service` Stage-1 contract: `health()`, `connect(string $accountId, string $encryptionKeyB64)`, `submitPhone(...)`, `submitCode(...)`, `submitPassword(...)`, `disconnect(string $accountId)`, `logout(string $accountId)`, `listChats(string $accountId, string $query = '', int $limit = 100)`, `listTopics(string $accountId, int $chatId, string $query = '')`, `resolveStoreBot(string $accountId, string $botUsername)`, `listMessages(...)`, `verifyMessage(...)`, `downloadFile(...)`, `forward(...)`, `cancelScheduled(...)`, `reconcile(...)`
  - `POST /internal/tdlib/events` protected by `VerifyTdlibWebhook` (`X-Timestamp` <= 60s skew, `X-Signature-256` = `hash_hmac('sha256', "{$ts}.{$rawBody}", $secret)`).

- [ ] **Step 1: Write the failing test in `apps/web/tests/Feature/TdlibIntegrationTest.php`**

```php
<?php

namespace Tests\Feature;

use App\Models\Dispatch;
use App\Models\DispatchTarget;
use App\Models\TelegramAccount;
use App\Services\TdlibClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class TdlibIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_tdlib_client_sends_internal_token_header_and_parses_response(): void
    {
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'secret-internal-tok',
        ]);

        Http::fake([
            'http://tdlib-service:8000/accounts/*/connect' => Http::response([
                'auth_status' => 'awaiting_phone',
                'telegram_user_id' => null,
                'username' => null,
            ], 200),
        ]);

        $client = app(TdlibClient::class);
        $res = $client->connect((string) Str::uuid(), 'a2V5');

        $this->assertSame('awaiting_phone', $res['auth_status']);
        Http::assertSent(fn ($req) => $req->hasHeader('X-Internal-Token', 'secret-internal-tok'));
    }

    public function test_webhook_rejects_invalid_signature_and_stale_timestamp(): void
    {
        config(['rajahemat.tdlib_webhook_secret' => 'whsec_123']);
        $account = TelegramAccount::create([
            'label' => 'Akun A',
            'auth_status' => 'ready',
            'session_key_encrypted' => 'k1',
        ]);

        $raw = json_encode([
            'event' => 'auth_state_changed',
            'account_id' => $account->id,
            'payload' => ['auth_status' => 'revoked'],
        ]);

        // Bad signature -> 401
        $now = (string) time();
        $this->call('POST', '/internal/tdlib/events', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_TIMESTAMP' => $now,
            'HTTP_X_SIGNATURE_256' => 'deadbeef',
        ], $raw)->assertStatus(401);

        // Stale timestamp (61s old) with valid signature -> 401
        $staleTs = (string) (time() - 61);
        $staleSig = hash_hmac('sha256', "{$staleTs}.{$raw}", 'whsec_123');
        $this->call('POST', '/internal/tdlib/events', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_TIMESTAMP' => $staleTs,
            'HTTP_X_SIGNATURE_256' => $staleSig,
        ], $raw)->assertStatus(401);

        $this->assertSame('ready', $account->fresh()->auth_status);
    }

    public function test_valid_revoked_webhook_updates_only_affected_account_and_pauses_pending_queue(): void
    {
        config(['rajahemat.tdlib_webhook_secret' => 'whsec_123']);
        $accA = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'k1']);
        $accB = TelegramAccount::create(['label' => 'B', 'auth_status' => 'ready', 'session_key_encrypted' => 'k2']);

        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $accA->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 1001,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo',
            'mode' => 'immediate',
            'confirmed_at' => now()->utc(),
        ]);
        DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001987654321,
            'target_name_snapshot' => 'LPM 1',
            'status' => 'pending',
        ]);

        $raw = json_encode([
            'event' => 'auth_state_changed',
            'account_id' => $accA->id,
            'payload' => ['auth_status' => 'revoked', 'telegram_user_id' => null, 'username' => null],
        ]);
        $ts = (string) time();
        $sig = hash_hmac('sha256', "{$ts}.{$raw}", 'whsec_123');

        $this->call('POST', '/internal/tdlib/events', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_TIMESTAMP' => $ts,
            'HTTP_X_SIGNATURE_256' => $sig,
        ], $raw)->assertOk();

        $accA->refresh();
        $accB->refresh();
        $this->assertSame('revoked', $accA->auth_status);
        $this->assertTrue($accA->is_queue_paused);
        $this->assertSame('session_revoked', $accA->pause_reason);
        $this->assertSame('ready', $accB->auth_status);
        $this->assertFalse($accB->is_queue_paused);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php apps/web/artisan test --filter=TdlibIntegrationTest`
Expected: FAIL (`Class "App\Services\TdlibClient" not found`)

- [ ] **Step 3: Implement `TdlibClient`, `TdlibServiceException`, `VerifyTdlibWebhook`, and `TdlibWebhookController`**

Implement:
- `TdlibClient`: wraps `Http::baseUrl(config('rajahemat.tdlib_base_url'))->withHeaders(['X-Internal-Token' => ...])->timeout(20)->acceptJson()`. Throws `TdlibServiceException` with sanitized error code/message (never logging OTP/password/key).
- `VerifyTdlibWebhook`: validates `X-Timestamp` integer within `abs(time() - $ts) <= 60`, computes `hash_hmac('sha256', "{$ts}.{$request->getContent()}", $secret)` and compares with `hash_equals` (rejects empty secret with 401).
- `TdlibWebhookController`: handles `auth_state_changed` inside a DB transaction (updates `auth_status`, `telegram_user_id`, `username`, `last_connected_at` on `ready`; sets `is_queue_paused = true, pause_reason = 'session_revoked'` on `revoked` when `pending` targets exist).
- Exclude `/internal/tdlib/events` from CSRF in `bootstrap/app.php`.

- [ ] **Step 4: Run test to verify it passes**

Run: `php apps/web/artisan test --filter=TdlibIntegrationTest`
Expected: 3 passed

- [ ] **Step 5: Commit**

```bash
git add apps/web
git commit -m "feat(web): add TdlibClient HTTP service and HMAC-verified internal webhook receiver"
```

---

### Task 4: Multi-Account Management (`/accounts`) — Login Wizard, Bot Toko, Disconnect/Logout & Archive

**Files:**
- Create: `apps/web/app/Services/AccountService.php`
- Create: `apps/web/app/Http/Controllers/AccountController.php`
- Create: `apps/web/resources/views/accounts/index.blade.php`
- Create: `apps/web/resources/views/accounts/wizard.blade.php`
- Modify: `apps/web/routes/web.php`
- Test: `apps/web/tests/Feature/AccountManagementTest.php`

**Interfaces:**
- Consumes: `TdlibClient`, `TelegramAccount`, `DispatchTarget`.
- Produces:
  - `AccountService` methods: `createAccount(string $label, ?string $storeBotUsername = null): TelegramAccount`, `submitPhone(...)`, `submitCode(...)`, `submitPassword(...)`, `reconnect(TelegramAccount $account)`, `disconnect(TelegramAccount $account)`, `logout(TelegramAccount $account)`, `archive(TelegramAccount $account)`, `resolveStoreBot(TelegramAccount $account, ?string $username = null)`, `resumePausedQueue(TelegramAccount $account)`, `cancelPausedQueue(TelegramAccount $account)`
  - Authenticated routes under `/accounts`: `GET /accounts`, `POST /accounts`, `GET /accounts/{account}/wizard`, `POST /accounts/{account}/auth/{phone|code|password}`, `POST /accounts/{account}/{reconnect|disconnect|logout|archive|resolve-store-bot|resume-queue|cancel-queue}`.

- [ ] **Step 1: Write the failing test in `apps/web/tests/Feature/AccountManagementTest.php`**

```php
<?php

namespace Tests\Feature;

use App\Models\Dispatch;
use App\Models\DispatchTarget;
use App\Models\TelegramAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AccountManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok-test',
            'rajahemat.store_bot_username' => '@rajahemat_bot',
        ]);
    }

    public function test_create_account_encrypts_key_and_completes_two_account_isolated_login(): void
    {
        $sentKeys = [];
        Http::fake([
            'http://tdlib-service:8000/accounts/*/connect' => function ($req) use (&$sentKeys) {
                $sentKeys[] = $req['encryption_key_b64'];
                return Http::response(['auth_status' => 'awaiting_phone'], 200);
            },
            'http://tdlib-service:8000/accounts/*/auth/phone' => Http::response(['auth_status' => 'awaiting_code'], 200),
            'http://tdlib-service:8000/accounts/*/auth/code' => Http::response(['auth_status' => 'awaiting_password'], 200),
            'http://tdlib-service:8000/accounts/*/auth/password' => Http::response([
                'auth_status' => 'ready',
                'telegram_user_id' => 900101,
                'username' => 'promo_a',
            ], 200),
            'http://tdlib-service:8000/accounts/*/store-bot/resolve' => Http::response([
                'chat_id' => 777000123456,
                'title' => 'Rajahemat Store Bot',
            ], 200),
        ]);

        $this->actingAs($this->owner)
            ->post('/accounts', ['label' => 'Akun Promo A'])
            ->assertRedirect();

        $accA = TelegramAccount::where('label', 'Akun Promo A')->firstOrFail();
        $rawEncrypted = DB::table('telegram_accounts')->where('id', $accA->id)->value('session_key_encrypted');
        $this->assertNotSame($sentKeys[0], $rawEncrypted);

        $this->actingAs($this->owner)->post("/accounts/{$accA->id}/auth/phone", ['phone_number' => '+628123456789'])->assertRedirect();
        $this->actingAs($this->owner)->post("/accounts/{$accA->id}/auth/code", ['code' => '12345'])->assertRedirect();
        $this->actingAs($this->owner)->post("/accounts/{$accA->id}/auth/password", ['password' => 'my-2fa'])->assertRedirect('/accounts');

        $accA->refresh();
        $this->assertSame('ready', $accA->auth_status);
        $this->assertSame(900101, (int) $accA->telegram_user_id);

        $this->actingAs($this->owner)
            ->post("/accounts/{$accA->id}/resolve-store-bot", ['store_bot_username' => '@rajahemat_bot'])
            ->assertRedirect();
        $this->assertSame(777000123456, (int) $accA->fresh()->store_bot_chat_id);

        // Rendered /accounts HTML must never expose the encryption key
        $page = $this->actingAs($this->owner)->get('/accounts')->assertOk();
        $page->assertSee('Akun Promo A')->assertDontSee($sentKeys[0]);
    }

    public function test_disconnect_logout_archive_and_paused_queue_recovery(): void
    {
        Http::fake([
            'http://tdlib-service:8000/accounts/*/disconnect' => Http::response(['disconnected' => true], 200),
            'http://tdlib-service:8000/accounts/*/logout' => Http::response(['logged_out' => true], 200),
        ]);

        $accA = TelegramAccount::create(['label' => 'Akun A', 'auth_status' => 'ready', 'telegram_user_id' => 111, 'session_key_encrypted' => 'kA']);
        $accB = TelegramAccount::create(['label' => 'Akun B', 'auth_status' => 'ready', 'telegram_user_id' => 222, 'session_key_encrypted' => 'kB']);

        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $accA->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 500,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo',
            'mode' => 'immediate',
            'confirmed_at' => now()->utc(),
        ]);
        $target = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001987654321,
            'target_name_snapshot' => 'LPM 1',
            'status' => 'pending',
        ]);

        // Disconnect A freezes A's pending queue while leaving B ready
        $this->actingAs($this->owner)->post("/accounts/{$accA->id}/disconnect")->assertRedirect('/accounts');
        $this->assertSame('disconnected', $accA->fresh()->auth_status);
        $this->assertTrue($accA->fresh()->is_queue_paused);
        $this->assertSame('ready', $accB->fresh()->auth_status);

        // Owner cancels paused queue explicitly -> target cancelled, pause cleared
        $this->actingAs($this->owner)->post("/accounts/{$accA->id}/cancel-queue")->assertRedirect('/accounts');
        $this->assertSame('cancelled', $target->fresh()->status);
        $this->assertFalse($accA->fresh()->is_queue_paused);

        // Archive soft-hides account while preserving dispatch history
        $this->actingAs($this->owner)->post("/accounts/{$accA->id}/archive")->assertRedirect('/accounts');
        $this->assertNotNull($accA->fresh()->archived_at);
        $this->assertDatabaseHas('dispatches', ['id' => $dispatch->id]);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php apps/web/artisan test --filter=AccountManagementTest`
Expected: FAIL (404 / missing `AccountController`)

- [ ] **Step 3: Implement `AccountService`, `AccountController`, routes, and Blade views**

Implement:
- `AccountService`: generates `base64_encode(random_bytes(32))` saved into encrypted `session_key_encrypted`; masks phone number (`+628***6789`) when storing `phone_number_masked`; handles stepped auth (`connect` -> `phone` -> `code` -> `password`), `disconnect` (preserves session key, sets `disconnected`, sets `is_queue_paused = true, pause_reason = 'manual_disconnect'` if `pending` targets exist), `logout` (clears `telegram_user_id`/`username`, sets `disconnected` & pauses pending targets), `archive` (sets `archived_at = now()`), `resumePausedQueue`, and `cancelPausedQueue` (atomically updates `pending` -> `cancelled` + logs `dispatch_events`).
- `AccountController` + `accounts/index.blade.php` (status badges, pending-queue alert with **Lanjutkan Antrean** / **Batalkan Antrean Tertunda**, separate **Putuskan Sementara** vs **Logout & Hapus Sesi** with confirm, **Arsipkan Akun**, `@bot_toko` config) + `accounts/wizard.blade.php` (stepped phone -> OTP -> 2FA form).

- [ ] **Step 4: Run test to verify it passes**

Run: `php apps/web/artisan test --filter=AccountManagementTest`
Expected: 2 passed

- [ ] **Step 5: Commit**

```bash
git add apps/web
git commit -m "feat(web): add multi-account management, stepped TDLib login wizard, and queue pause controls"
```

---

### Task 5: Saved Groups, Forum Topics, Per-Account Tags & Target Deduplication (`/accounts/{account}/groups`)

**Files:**
- Create: `apps/web/app/Services/TargetDeduplicator.php`
- Create: `apps/web/app/Http/Controllers/SavedGroupController.php`
- Create: `apps/web/app/Http/Controllers/TagController.php`
- Create: `apps/web/resources/views/groups/index.blade.php`
- Modify: `apps/web/routes/web.php`
- Test: `apps/web/tests/Feature/SavedGroupsAndDeduplicationTest.php`

**Interfaces:**
- Consumes: `TelegramAccount`, `SavedGroup`, `Tag`, `TdlibClient`.
- Produces:
  - `TargetDeduplicator::resolve(TelegramAccount $account, array $savedGroupIds, array $tagIds): Collection<int, SavedGroup>` returning unique active `SavedGroup` models scoped strictly to `$account` deduplicated by `chat_id . ':' . ($topic_id ?? 0)`.
  - Routes:
    - `GET /accounts/{account}/groups` (search & tag filter)
    - `GET /accounts/{account}/groups/telegram-chats` & `GET /accounts/{account}/groups/telegram-chats/{chatId}/topics` (JSON/Blade helpers calling `TdlibClient`)
    - `POST /accounts/{account}/groups`, `PATCH /accounts/{account}/groups/{group}`, `POST /accounts/{account}/groups/{group}/toggle`
    - `POST /accounts/{account}/tags`, `DELETE /accounts/{account}/tags/{tag}`

- [ ] **Step 1: Write the failing test in `apps/web/tests/Feature/SavedGroupsAndDeduplicationTest.php`**

```php
<?php

namespace Tests\Feature;

use App\Models\SavedGroup;
use App\Models\Tag;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\TargetDeduplicator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SavedGroupsAndDeduplicationTest extends TestCase
{
    use RefreshDatabase;

    public function test_groups_and_tags_are_isolated_per_account_and_duplicate_save_is_handled_cleanly(): void
    {
        $owner = User::factory()->create();
        $accA = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'kA']);
        $accB = TelegramAccount::create(['label' => 'B', 'auth_status' => 'ready', 'session_key_encrypted' => 'kB']);

        // Save forum group with topic + non-forum group without topic on Account A
        $this->actingAs($owner)->post("/accounts/{$accA->id}/groups", [
            'chat_id' => -1001987654321,
            'topic_id' => 4294967296,
            'chat_title' => 'LPM Forum',
            'topic_title' => 'Lapak Promo',
            'is_forum' => true,
            'posting_rules_note' => 'Maks 1x/jam',
        ])->assertRedirect();

        $this->actingAs($owner)->post("/accounts/{$accA->id}/groups", [
            'chat_id' => -1001111111111,
            'topic_id' => null,
            'chat_title' => 'LPM Biasa',
            'is_forum' => false,
        ])->assertRedirect();

        // Duplicate non-forum group save on Account A must NOT 500 or create a duplicate row
        $this->actingAs($owner)->post("/accounts/{$accA->id}/groups", [
            'chat_id' => -1001111111111,
            'topic_id' => null,
            'chat_title' => 'LPM Biasa',
            'is_forum' => false,
        ])->assertSessionHasErrors('chat_id');

        $this->assertSame(2, SavedGroup::where('telegram_account_id', $accA->id)->count());

        // Cross-account IDOR: attempting to toggle Account A's group via Account B URL -> 404
        $groupA = SavedGroup::where('telegram_account_id', $accA->id)->firstOrFail();
        $this->actingAs($owner)
            ->post("/accounts/{$accB->id}/groups/{$groupA->id}/toggle")
            ->assertNotFound();
    }

    public function test_deduplicator_counts_overlapping_tags_once_and_excludes_inactive_or_other_account(): void
    {
        $accA = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'kA']);
        $accB = TelegramAccount::create(['label' => 'B', 'auth_status' => 'ready', 'session_key_encrypted' => 'kB']);

        $g1 = SavedGroup::create([
            'telegram_account_id' => $accA->id,
            'chat_id' => -1001987654321,
            'topic_id' => 4294967296,
            'chat_title' => 'LPM Forum',
            'topic_title' => 'Lapak',
            'is_forum' => true,
            'is_active' => true,
        ]);
        $g2 = SavedGroup::create([
            'telegram_account_id' => $accA->id,
            'chat_id' => -1001111111111,
            'topic_id' => null,
            'chat_title' => 'LPM Biasa',
            'is_forum' => false,
            'is_active' => true,
        ]);
        $gInactive = SavedGroup::create([
            'telegram_account_id' => $accA->id,
            'chat_id' => -1003333333333,
            'topic_id' => null,
            'chat_title' => 'LPM Nonaktif',
            'is_forum' => false,
            'is_active' => false,
        ]);
        $gOther = SavedGroup::create([
            'telegram_account_id' => $accB->id,
            'chat_id' => -1004444444444,
            'topic_id' => null,
            'chat_title' => 'LPM Akun B',
            'is_forum' => false,
            'is_active' => true,
        ]);

        $tagPagi = Tag::create(['telegram_account_id' => $accA->id, 'name' => 'LPM Pagi']);
        $tagUtama = Tag::create(['telegram_account_id' => $accA->id, 'name' => 'LPM Utama']);
        // g1 belongs to BOTH overlapping tags; gInactive belongs to tagPagi
        $g1->tags()->attach([$tagPagi->id, $tagUtama->id]);
        $g2->tags()->attach([$tagUtama->id]);
        $gInactive->tags()->attach([$tagPagi->id]);

        $resolved = app(TargetDeduplicator::class)->resolve(
            $accA,
            savedGroupIds: [$g1->id, $gOther->id, $gInactive->id],
            tagIds: [$tagPagi->id, $tagUtama->id],
        );

        $this->assertCount(2, $resolved);
        $this->assertEqualsCanonicalizing([$g1->id, $g2->id], $resolved->pluck('id')->all());
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php apps/web/artisan test --filter=SavedGroupsAndDeduplicationTest`
Expected: FAIL (`Class "App\Services\TargetDeduplicator" not found`)

- [ ] **Step 3: Implement `TargetDeduplicator`, `SavedGroupController`, `TagController`, routes, and `groups/index.blade.php`**

Implement:
- `TargetDeduplicator::resolve`: queries `SavedGroup::where('telegram_account_id', $account->id)->where('is_active', true)` matching either `id IN $savedGroupIds` OR `whereHas('tags', fn ($q) => $q->where('tags.telegram_account_id', $account->id)->whereIn('tags.id', $tagIds))`, then applies `->unique(fn ($g) => $g->chat_id . ':' . ($g->topic_id ?? 0))->values()`.
- `SavedGroupController`: enforces scoped route binding (`scopeBindings()`) so `{group}` must belong to `{account}` (cross-account -> 404); validates uniqueness `(telegram_account_id, chat_id, COALESCE(topic_id, 0))` cleanly before insert (returning validation error on `chat_id` rather than 500); exposes AJAX/JSON endpoints for fetching live Telegram chats & forum topics from `TdlibClient`; supports editing tags, `posting_rules_note`, and toggling `is_active`.
- `TagController`: scoped to `{account}`, validates case-insensitive uniqueness per account.
- `resources/views/groups/index.blade.php`: account switcher at top, Alpine.js *"Tambah dari Telegram"* sync panel (search chats -> auto-load forum topics when `is_forum = true`), search + tag filter bar, saved group list with tag chips, posting rules note, and Aktif/Nonaktif toggle.

- [ ] **Step 4: Run test to verify it passes**

Run: `php apps/web/artisan test --filter=SavedGroupsAndDeduplicationTest`
Expected: 2 passed

- [ ] **Step 5: Commit**

```bash
git add apps/web
git commit -m "feat(web): add per-account saved groups, forum topics, tags, and target deduplicator"
```

---

### Task 6: Scheduler Bootstrap (`rajahemat:sync-tdlib-clients`) & Docker Compose Web/Worker/Scheduler Stack

**Files:**
- Create: `apps/web/app/Console/Commands/SyncTdlibClientsCommand.php`
- Modify: `apps/web/routes/console.php`
- Create: `docker/web/Dockerfile`
- Modify: `docker-compose.yml`
- Modify: `.env.example`
- Test: `apps/web/tests/Feature/SyncTdlibClientsCommandTest.php`

**Interfaces:**
- Consumes: `TelegramAccount`, `TdlibClient`.
- Produces:
  - Artisan command `php artisan rajahemat:sync-tdlib-clients` scheduled every minute in `routes/console.php`
  - `docker/web/Dockerfile` (PHP 8.4 + `pdo_pgsql` + Composer + Vite asset build)
  - Updated `docker-compose.yml` adding `web`, `worker`, `scheduler` connected to `internal_net` (Caddy TLS proxy added in Tahap 4).

- [ ] **Step 1: Write the failing test in `apps/web/tests/Feature/SyncTdlibClientsCommandTest.php`**

```php
<?php

namespace Tests\Feature;

use App\Models\TelegramAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SyncTdlibClientsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_sync_command_reconnects_only_missing_ready_unarchived_accounts(): void
    {
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok-test',
        ]);

        $readyAlreadyUp = TelegramAccount::create(['label' => 'Up', 'auth_status' => 'ready', 'session_key_encrypted' => 'k1']);
        $readyNeedsWake = TelegramAccount::create(['label' => 'Wake', 'auth_status' => 'ready', 'session_key_encrypted' => 'k2']);
        $disconnected = TelegramAccount::create(['label' => 'Off', 'auth_status' => 'disconnected', 'session_key_encrypted' => 'k3']);
        $revoked = TelegramAccount::create(['label' => 'Revoked', 'auth_status' => 'revoked', 'session_key_encrypted' => 'k4']);
        $archivedReady = TelegramAccount::create([
            'label' => 'Archived',
            'auth_status' => 'ready',
            'session_key_encrypted' => 'k5',
            'archived_at' => now()->utc(),
        ]);

        $reconnectedIds = [];
        Http::fake([
            'http://tdlib-service:8000/health' => Http::response([
                'status' => 'ok',
                'active_accounts' => [
                    ['account_id' => $readyAlreadyUp->id, 'auth_status' => 'ready'],
                ],
            ], 200),
            'http://tdlib-service:8000/accounts/*/connect' => function ($req) use (&$reconnectedIds) {
                preg_match('#/accounts/([^/]+)/connect#', $req->url(), $m);
                $reconnectedIds[] = $m[1];
                return Http::response(['auth_status' => 'ready'], 200);
            },
        ]);

        $this->artisan('rajahemat:sync-tdlib-clients')->assertExitCode(0);

        $this->assertSame([$readyNeedsWake->id], $reconnectedIds);
        $this->assertNotContains($disconnected->id, $reconnectedIds);
        $this->assertNotContains($revoked->id, $reconnectedIds);
        $this->assertNotContains($archivedReady->id, $reconnectedIds);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php apps/web/artisan test --filter=SyncTdlibClientsCommandTest`
Expected: FAIL (`Command "rajahemat:sync-tdlib-clients" is not defined`)

- [ ] **Step 3: Implement `SyncTdlibClientsCommand`, schedule registration, `docker/web/Dockerfile`, and `docker-compose.yml` update**

Implement:
- `SyncTdlibClientsCommand`: calls `TdlibClient::health()`, collects active `account_id`s, queries `TelegramAccount::where('auth_status', 'ready')->whereNull('archived_at')`, and calls `TdlibClient::connect($account->id, $account->session_key_encrypted)` for each missing account (catching per-account errors so one failure does not abort other accounts).
- Register `Schedule::command('rajahemat:sync-tdlib-clients')->everyMinute()->withoutOverlapping();` in `apps/web/routes/console.php`.
- `docker/web/Dockerfile`: multi-stage Node (Vite build) + PHP 8.4-cli/fpm with `pdo_pgsql`, `mbstring`, `openssl`, `bcmath`, `pcntl`, non-root user, private preview storage dir.
- Update `docker-compose.yml` & `.env.example` with `web`, `worker` (`php artisan queue:work database --tries=1 --timeout=90`), `scheduler` (`php artisan schedule:work`), and `laravel_private_storage` volume.

- [ ] **Step 4: Run full Laravel + Python test suites**

Run:
- `php apps/web/artisan test`
- `services\tdlib-service\.venv\Scripts\pytest.exe services/tdlib-service/tests -q`
Expected: ALL Laravel tests AND all 36 Python tests pass (0 failed)

- [ ] **Step 5: Commit**

```bash
git add apps/web docker/web/Dockerfile docker-compose.yml .env.example
git commit -m "feat(web): add TDLib client bootstrap scheduler and Docker Compose web/worker/scheduler stack"
```
