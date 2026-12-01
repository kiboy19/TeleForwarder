# Tahap 4: Uji Kegagalan/Chaos, Hardening Caddy HTTPS & Rilis Terbatas Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Harden the Rajahemat Forward Promo production stack with a Caddy HTTPS reverse proxy (blocking public `/internal/*` with HTTP 403), structured JSON logging with deep secret redaction and request correlation IDs, Stage-3 reliability/edge-case hardening, an automated fault/chaos acceptance suite covering every Spec Section 11 failure scenario, and a VPS deployment + limited LPM release runbook.

**Architecture:** Caddy (`caddy:2-alpine`) sits as the sole public entrypoint on `edge_net` (ports 80/443), terminates TLS, injects strict security headers, blocks `/internal/*` with `403`, and proxies to `web:80`. Laravel trusts the reverse proxy (`TRUSTED_PROXIES`), emits structured JSON logs to `stderr` with `request_id` correlation and deep secret scrubbing (`RedactSensitiveProcessor`), and passes a comprehensive fault/chaos test suite proving zero double-send, honest `needs_check` handling, and zero secret leaks across both Laravel and `tdlib-service`.

**Tech Stack:** Caddy 2 (`caddy:2-alpine`), Docker Compose, PHP 8.4/8.5, Laravel 13, Monolog JSON formatter, Python 3.12+ / FastAPI (`tdlib-service`), PHPUnit & pytest, Bash verification script.

**Local Environment Note:** Docker and `pdo_pgsql` are not installed on this Windows dev machine. All PHPUnit, pytest, Vite, and Caddyfile/Compose syntax checks run locally; live multi-container HTTPS/PostgreSQL/TDLib verification is packaged in `scripts/verify_stage4_deployment.sh` and `docs/runbooks/vps-deploy-and-limited-release.md` for execution directly on the VPS before limited LPM rollout.

---

## File Map

- Create: `docker/caddy/Caddyfile`
- Modify: `docker-compose.yml` (add `caddy` service on `edge_net`, `LOG_CHANNEL=stderr`, `TRUSTED_PROXIES`, `web` healthcheck)
- Modify: `.env.example` (add `APP_DOMAIN`, `CADDY_EMAIL`, `TRUSTED_PROXIES`, `LOG_CHANNEL`, `DB_QUEUE_RETRY_AFTER`)
- Create: `apps/web/app/Http/Middleware/SecurityHeaders.php`
- Create: `apps/web/app/Http/Middleware/RequestIdMiddleware.php`
- Modify: `apps/web/bootstrap/app.php` (trust proxies, register `RequestIdMiddleware` and `SecurityHeaders`)
- Modify: `apps/web/app/Logging/RedactSensitiveProcessor.php` (also scrub inline sensitive patterns in log `message`)
- Modify: `apps/web/config/logging.php` (structured JSON `stderr` channel with `RedactSensitiveProcessor`)
- Modify: `apps/web/app/Jobs/ProcessAccountQueueJob.php` (re-check 15s cutoff right before `forward()`, accurate `session_revoked_paused` event type)
- Modify: `apps/web/app/Services/ScheduleTimeValidator.php` (reject overflowing calendar dates via `getLastErrors()`)
- Modify: `apps/web/app/Services/PreviewStorageService.php` & `apps/web/app/Http/Controllers/PreviewController.php` (sniff MIME from saved file, `X-Content-Type-Options: nosniff`, `clearstatcache(true, $full)`)
- Modify: `apps/web/app/Http/Controllers/DispatchHistoryController.php` (`has_photo` check on `retryFailed`, `< startOfNextDay()` for `date_to`)
- Modify: `apps/web/resources/views/dispatches/show.blade.php` & `apps/web/resources/views/dispatches/index.blade.php` (neutral note box when `error_code === null`, `Diproses` badge on history index)
- Create: `apps/web/tests/Feature/SecurityHardeningTest.php`
- Create: `apps/web/tests/Feature/LogSanitizationAndObservabilityTest.php`
- Create: `apps/web/tests/Feature/ReliabilityPolishTest.php`
- Create: `apps/web/tests/Feature/Stage4ChaosAndRecoveryTest.php`
- Create: `scripts/verify_stage4_deployment.sh`
- Create: `docs/runbooks/vps-deploy-and-limited-release.md`

---

### Task 1: Edge & Transport Security Hardening (Caddy HTTPS Proxy, `/internal/*` 403 Block, Trusted Proxies, Security Headers)

**Files:**
- Create: `docker/caddy/Caddyfile`
- Modify: `docker-compose.yml`
- Modify: `.env.example`
- Create: `apps/web/app/Http/Middleware/SecurityHeaders.php`
- Modify: `apps/web/bootstrap/app.php`
- Test: `apps/web/tests/Feature/SecurityHardeningTest.php`

**Interfaces:**
- Produces:
  - `docker/caddy/Caddyfile`: terminates TLS for `{$APP_DOMAIN}`, blocks `/internal/*` with `403`, sets HSTS/nosniff/frame/referrer headers, proxies to `web:80`.
  - `SecurityHeaders` middleware: sets `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, `Permissions-Policy: camera=(), microphone=(), geolocation=()`.
  - `bootstrap/app.php`: configures `$middleware->trustProxies(at: env('TRUSTED_PROXIES', '*'))` so `X-Forwarded-Proto: https` from Caddy works seamlessly with `SESSION_SECURE_COOKIE=true`.

- [ ] **Step 1: Write the failing test in `apps/web/tests/Feature/SecurityHardeningTest.php`**

```php
<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_responses_include_hardened_security_headers_and_honor_forwarded_https(): void
    {
        $res = $this->withHeaders([
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'promo.rajahemat.id',
        ])->get('/login');

        $res->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'no-referrer');

        $this->assertTrue(request()->isSecure());
    }

    public function test_caddyfile_blocks_internal_routes_with_403_and_proxies_web(): void
    {
        $caddyfile = file_get_contents(base_path('../../docker/caddy/Caddyfile'));
        $this->assertIsString($caddyfile);
        $this->assertStringContainsString('respond /internal/* 403', $caddyfile);
        $this->assertStringContainsString('reverse_proxy web:80', $caddyfile);
        $this->assertStringContainsString('Strict-Transport-Security', $caddyfile);

        $compose = file_get_contents(base_path('../../docker-compose.yml'));
        $this->assertIsString($compose);
        $this->assertStringContainsString('caddy:2-alpine', $compose);
        $this->assertStringContainsString('443:443', $compose);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `Push-Location apps/web; php artisan test --filter=SecurityHardeningTest; Pop-Location`
Expected: FAIL (missing headers, `request()->isSecure()` false, missing `docker/caddy/Caddyfile`).

- [ ] **Step 3: Implement `docker/caddy/Caddyfile`, update `docker-compose.yml` & `.env.example`, add `SecurityHeaders` middleware and `trustProxies`**

Implement:
- `docker/caddy/Caddyfile`:
  - Global `email {$CADDY_EMAIL}` block.
  - Site block `{$APP_DOMAIN}`:
    - `encode zstd gzip`
    - `respond /internal/* 403` (strictly prevents public internet from reaching `/internal/tdlib/events` even if HMAC secret were probed).
    - `header { Strict-Transport-Security "max-age=31536000; includeSubDomains" X-Content-Type-Options "nosniff" X-Frame-Options "DENY" Referrer-Policy "no-referrer" -Server }`
    - `reverse_proxy web:80`
- `docker-compose.yml`:
  - Add `caddy` service (`image: caddy:2-alpine`, ports `80:80` and `443:443`, mounts `./docker/caddy/Caddyfile:/etc/caddy/Caddyfile:ro`, `caddy_data:/data`, `caddy_config:/config`, `depends_on: web`, attached **only** to `edge_net` — never `internal_net`).
  - Add `TRUSTED_PROXIES: ${TRUSTED_PROXIES:-*}` and `LOG_CHANNEL: ${LOG_CHANNEL:-stderr}` to `x-laravel-env`.
  - Add `healthcheck` on `web` hitting `http://127.0.0.1/up`.
  - Declare `caddy_data:` and `caddy_config:` volumes.
- `.env.example`: document `APP_DOMAIN`, `CADDY_EMAIL`, `TRUSTED_PROXIES`, `LOG_CHANNEL`, `DB_QUEUE_RETRY_AFTER`.
- `SecurityHeaders` middleware appended to web/global middleware stack in `bootstrap/app.php`, alongside `$middleware->trustProxies(at: env('TRUSTED_PROXIES', '*'))`.

- [ ] **Step 4: Run test to verify it passes**

Run: `Push-Location apps/web; php artisan test --filter=SecurityHardeningTest; Pop-Location`
Expected: 2 passed.

- [ ] **Step 5: Commit**

```bash
git add docker/caddy/Caddyfile docker-compose.yml .env.example apps/web
git commit -m "feat(infra): add Caddy HTTPS proxy with /internal/* 403 block, trusted proxies, and security headers"
```

---

### Task 2: Structured JSON Logging, Request Correlation ID, & Deep Secret Redaction

**Files:**
- Create: `apps/web/app/Http/Middleware/RequestIdMiddleware.php`
- Modify: `apps/web/bootstrap/app.php`
- Modify: `apps/web/app/Logging/RedactSensitiveProcessor.php`
- Modify: `apps/web/config/logging.php`
- Test: `apps/web/tests/Feature/LogSanitizationAndObservabilityTest.php`
- Test: `services/tdlib-service/tests/test_security_and_logging.py` (extend with webhook/forward secret leak check)

**Interfaces:**
- Produces:
  - `RequestIdMiddleware`: reads valid incoming `X-Request-Id` (or generates UUID), shares `['request_id' => $id]` via `Log::shareContext()`, and echoes `X-Request-Id` on the response.
  - `RedactSensitiveProcessor`: redacts sensitive keys recursively in `context` & `extra` AND scrubs inline secret patterns (`Bearer ...`, `X-Internal-Token=...`, `phone_number=...`, `code=...`, `password=...`, `encryption_key_b64=...`) inside `record->message`.
  - `config/logging.php`: configures `stderr` channel with `Monolog\Formatter\JsonFormatter::class` and `[PsrLogMessageProcessor::class, App\Logging\RedactSensitiveProcessor::class]`.

- [ ] **Step 1: Write the failing test in `apps/web/tests/Feature/LogSanitizationAndObservabilityTest.php`**

```php
<?php

namespace Tests\Feature;

use App\Logging\RedactSensitiveProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Monolog\Formatter\JsonFormatter;
use Monolog\Level;
use Monolog\LogRecord;
use Tests\TestCase;

class LogSanitizationAndObservabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_requests_attach_request_id_header_for_observability(): void
    {
        $res = $this->get('/login');
        $res->assertOk();
        $this->assertNotEmpty($res->headers->get('X-Request-Id'));

        $custom = 'req-stage4-trace-001';
        $this->withHeader('X-Request-Id', $custom)
            ->get('/login')
            ->assertHeader('X-Request-Id', $custom);
    }

    public function test_stderr_channel_uses_json_formatter_and_redacts_context_and_inline_message_secrets(): void
    {
        $stderrConfig = config('logging.channels.stderr');
        $this->assertSame(JsonFormatter::class, $stderrConfig['formatter']);
        $this->assertContains(RedactSensitiveProcessor::class, $stderrConfig['processors']);

        $processor = new RedactSensitiveProcessor();
        $record = new LogRecord(
            datetime: new \DateTimeImmutable(),
            channel: 'production',
            level: Level::Error,
            message: 'Auth error phone_number=+6281234567890 code=998877 password=My2FaSecret! Bearer tok_super_secret',
            context: [
                'code' => '998877',
                'password' => 'My2FaSecret!',
                'encryption_key_b64' => 'base64secretkey==',
                'nested' => ['x-internal-token' => 'internal_tok_123', 'dispatch_id' => 42],
            ],
        );

        $sanitized = $processor($record);

        $this->assertStringNotContainsString('+6281234567890', $sanitized->message);
        $this->assertStringNotContainsString('998877', $sanitized->message);
        $this->assertStringNotContainsString('My2FaSecret!', $sanitized->message);
        $this->assertStringNotContainsString('tok_super_secret', $sanitized->message);
        $this->assertSame('[REDACTED]', $sanitized->context['code']);
        $this->assertSame('[REDACTED]', $sanitized->context['password']);
        $this->assertSame('[REDACTED]', $sanitized->context['encryption_key_b64']);
        $this->assertSame('[REDACTED]', $sanitized->context['nested']['x-internal-token']);
        $this->assertSame(42, $sanitized->context['nested']['dispatch_id']);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `Push-Location apps/web; php artisan test --filter=LogSanitizationAndObservabilityTest; Pop-Location`
Expected: FAIL (missing `X-Request-Id`, `stderr` formatter/processor missing, message not scrubbed).

- [ ] **Step 3: Implement `RequestIdMiddleware`, enhance `RedactSensitiveProcessor`, and configure JSON `stderr` channel**

Implement:
- `RequestIdMiddleware`: sanitize incoming `X-Request-Id` (`preg_match('/^[A-Za-z0-9._-]{4,64}$/')`) or generate `(string) Str::uuid()`, call `Log::shareContext(['request_id' => $requestId])`, attach `X-Request-Id` response header.
- Register `RequestIdMiddleware` in `apps/web/bootstrap/app.php`.
- `RedactSensitiveProcessor`: scrub inline `key=value` / `key: value` patterns for sensitive keys plus `Bearer <token>` in `$record->message`, in addition to recursive `context` & `extra` redaction.
- `apps/web/config/logging.php`: set `'formatter' => env('LOG_STDERR_FORMATTER', \Monolog\Formatter\JsonFormatter::class)` and `'processors' => [PsrLogMessageProcessor::class, App\Logging\RedactSensitiveProcessor::class]` on `stderr`.

- [ ] **Step 4: Run test to verify it passes**

Run: `Push-Location apps/web; php artisan test --filter=LogSanitizationAndObservabilityTest; Pop-Location`
Expected: 2 passed.

- [ ] **Step 5: Commit**

```bash
git add apps/web
git commit -m "feat(observability): add request correlation ID, JSON stderr logging, and message secret redaction"
```

---

### Task 3: Production Edge-Case & Reliability Polish (Stage-3 Audit Hardening)

**Files:**
- Modify: `apps/web/app/Jobs/ProcessAccountQueueJob.php`
- Modify: `apps/web/app/Services/ScheduleTimeValidator.php`
- Modify: `apps/web/app/Services/PreviewStorageService.php`
- Modify: `apps/web/app/Http/Controllers/PreviewController.php`
- Modify: `apps/web/app/Http/Controllers/DispatchHistoryController.php`
- Modify: `apps/web/resources/views/dispatches/show.blade.php`
- Modify: `apps/web/resources/views/dispatches/index.blade.php`
- Test: `apps/web/tests/Feature/ReliabilityPolishTest.php`

**Interfaces:**
- Tightens 6 real-world edge cases identified during Stage-3 review:
  1. Re-check the 15-second `SCHEDULE_TIME_PASSED` cutoff right before calling `$tdlib->forward()` (guards against slow `verifyMessage()`).
  2. Emit accurate `session_revoked_paused` event type (instead of `peer_flood_paused`) when account is paused due to `SESSION_REVOKED`/`AUTH_KEY_UNREGISTERED`.
  3. Reject invalid calendar dates like `2026-02-31T10:00` in `ScheduleTimeValidator::parseWibToUtc()` via `CarbonImmutable::getLastErrors()`.
  4. Detect real image MIME type in `PreviewStorageService` & `PreviewController` (instead of hardcoded `image/jpeg`), clear `stat` cache before `filemtime()`, and send `X-Content-Type-Options: nosniff`.
  5. Enforce `has_photo` verification in `DispatchHistoryController::retryFailed()` and use `< startOfNextDay()` for `date_to` filtering in `DispatchHistoryController::index()`.
  6. Render owner manual resolution notes neutrally (not in a red error alert) when `error_code === null` in `dispatches/show.blade.php`, and display `Diproses` count badge in `dispatches/index.blade.php`.

- [ ] **Step 1: Write the failing test in `apps/web/tests/Feature/ReliabilityPolishTest.php`**

Cover:
1. `ScheduleTimeValidator::parseWibToUtc('2026-02-31T10:00')` throws `ValidationException` (does not silently roll into March 3).
2. `ProcessAccountQueueJob` encountering `SESSION_REVOKED` records `event_type = 'session_revoked_paused'` (not `peer_flood_paused`), and a scheduled target 10 seconds before due time (`now + 10s`) fails with `SCHEDULE_TIME_PASSED` without calling `/forward`.
3. `PreviewController::showDispatchPreview()` serves PNG bytes with `Content-Type: image/png` and `X-Content-Type-Options: nosniff`.
4. `DispatchHistoryController::retryFailed()` rejects retry if `verifyMessage()` returns `has_photo: false`.
5. `dispatches/show.blade.php` renders manual resolution note without red `bg-rose-50` error styling when target was resolved as `sent` (`error_code = null`), and `dispatches/index.blade.php` shows `Diproses` badge when a target is `processing`.

- [ ] **Step 2: Run test to verify it fails**

Run: `Push-Location apps/web; php artisan test --filter=ReliabilityPolishTest; Pop-Location`
Expected: FAIL on all 5 assertions.

- [ ] **Step 3: Implement the 6 polish improvements cleanly across the 7 files**

Keep each change minimal and surgical (no new abstractions).

- [ ] **Step 4: Run test to verify it passes**

Run: `Push-Location apps/web; php artisan test --filter=ReliabilityPolishTest; Pop-Location`
Expected: 5 passed.

- [ ] **Step 5: Commit**

```bash
git add apps/web
git commit -m "fix(web): harden schedule cutoff/calendar validation, preview MIME, retry photo check, and status UI"
```

---

### Task 4: Comprehensive Fault, Chaos & Recovery Acceptance Suite (Spec Section 11 Gate)

**Files:**
- Create: `apps/web/tests/Feature/Stage4ChaosAndRecoveryTest.php`
- Modify: `services/tdlib-service/tests/test_security_and_logging.py` (add chaos log-sanitization check for failed forward/auth/webhook paths)

**Interfaces:**
- Verifies EVERY acceptance scenario mandated by Spec Section 11 (**Tahap 4**):
  1. **Revoked session mid-queue + Multi-Account Isolation:** Account A gets `SESSION_REVOKED` on target #1 of 3 → Account A becomes `revoked` & `is_queue_paused = true`, targets #2 & #3 remain frozen in `pending`; meanwhile Account B runs its own dispatch end-to-end to `sent` with zero interference. After Account A re-authenticates, owner explicitly chooses either **Lanjutkan Antrean** (dispatches worker) or **Batalkan Antrean Tertunda** (marks remaining `pending` → `cancelled`).
  2. **Partial group permission failure (1 of N):** Target #1 returns `CHAT_WRITE_FORBIDDEN`, Target #2 returns `TOPIC_CLOSED`, Target #3 succeeds → Targets #1–#2 `failed`, Target #3 `sent` via webhook, account stays unpaused.
  3. **Protected / Deleted source message mid-dispatch:** Target #1 hits `PROTECTED_CONTENT` → Target #1 and all `pending` siblings fail atomically in DB, while an already-`cancelled` sibling stays `cancelled` (never overwritten).
  4. **Concurrent double-submit race (`UniqueConstraintViolationException`):** Simulates concurrent DB unique-key collision on both `DispatchCreator::create()` and `POST /dispatches/{dispatch}/retry-failed` → exactly 1 `Dispatch`, zero HTTP 500, zero double-send.
  5. **`FLOOD_WAIT` cooldown & post-cooldown recovery:** Account receives `FLOOD_WAIT` (30s) → target returns to `pending` with `next_retry_at`, worker respects `cooldown_until` (does NOT call `/forward` while cooldown active), then succeeds automatically once time advances past cooldown (`Carbon::setTestNow`).
  6. **Worker crash/restart while `processing`:** Target stuck in `processing` with `locked_at = now - 4 min` and sibling still `pending` → `rajahemat:reconcile-targets` reconciles stuck target (`sent` or `needs_check`) and re-dispatches `ProcessAccountQueueJob` for the remaining `pending` target without ever auto-retrying the `needs_check` target.
  7. **VPS offline past scheduled time:** Three scheduled targets overdue by 10 minutes → `rajahemat:reconcile-targets` transitions confirmed target → `sent`, delayed target → `scheduled`, missing/busy group target → `needs_check` (never false `Terkirim`).
  8. **Cancel vs Publish race (`already_missing -> inconclusive -> needs_check`) + Mixed 4-status Retry (UR-09):** Cancelling a scheduled target returning `already_missing: true` with `inconclusive` reconcile marks `needs_check`; retrying a dispatch containing `sent` + `cancelled` + `needs_check` + `failed` targets clones strictly the `failed` target only.

- [ ] **Step 1: Write `apps/web/tests/Feature/Stage4ChaosAndRecoveryTest.php` and extend `services/tdlib-service/tests/test_security_and_logging.py`**

Implement all 8 chaos & recovery test methods in `Stage4ChaosAndRecoveryTest.php` (using `Carbon::setTestNow` cleanly with `tearDown` reset) and add the `tdlib-service` secret-redaction check across auth/forward error logs.

- [ ] **Step 2: Run full Laravel & Python suites + Vite build**

Run:
- `Push-Location apps/web; php artisan test; npm.cmd run build; Pop-Location`
- `services\tdlib-service\.venv\Scripts\pytest.exe services/tdlib-service/tests -q`

Expected: ALL Laravel tests + ALL Python tests pass with 0 failures, Vite build exits 0. (If any chaos test uncovers a real defect in production code, fix it via TDD before proceeding!)

- [ ] **Step 3: Commit**

```bash
git add apps/web services/tdlib-service
git commit -m "test(chaos): add Stage-4 fault, chaos, reconciliation, and multi-account isolation acceptance suite"
```

---

### Task 5: VPS Deployment Verification Script & Limited Release Runbook

**Files:**
- Create: `scripts/verify_stage4_deployment.sh`
- Create: `docs/runbooks/vps-deploy-and-limited-release.md`

**Interfaces:**
- `scripts/verify_stage4_deployment.sh`: non-destructive post-deploy smoke test script accepting `APP_DOMAIN` (e.g., `./scripts/verify_stage4_deployment.sh promo.rajahemat.id`) that verifies:
  1. `http://$APP_DOMAIN/` redirects (301/308) to `https://`.
  2. `https://$APP_DOMAIN/up` returns HTTP `200`.
  3. `https://$APP_DOMAIN/internal/tdlib/events` returns HTTP **`403`** (Caddy block verified).
  4. `https://$APP_DOMAIN/register` returns HTTP **`404`** (single-owner lockdown verified).
  5. Response headers include `Strict-Transport-Security`, `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, and `X-Request-Id`.
  6. `docker compose ps` shows `postgres`, `tdlib-service`, `web`, `worker`, `scheduler`, and `caddy` running/healthy.
  7. `docker compose logs --since 10m` contains zero unredacted `TELEGRAM_API_HASH` or `TDLIB_INTERNAL_TOKEN` values.
- `docs/runbooks/vps-deploy-and-limited-release.md`: concise Indonesian operational guide covering:
  1. Prasyarat VPS (Docker Engine + Compose v2, DNS A-record, port firewall 80/443 saja).
  2. Inisialisasi `.env` (`chmod 600`), pembuatan secret acak (`openssl rand -hex 32`), build image `tdlib-base` pinned commit.
  3. First-time boot (`docker compose up -d`), migrasi DB (`migrate --force`), dan pembuatan akun pemilik tunggal (`rajahemat:create-owner`).
  4. Eksekusi `scripts/verify_stage4_deployment.sh` dan `services/tdlib-service/scripts/verify_stage1_live.py`.
  5. Checklist Rilis Terbatas (1 akun dulu + 2–3 grup LPM uji → pantau 24 jam → tambah akun ke-2 & grup lain bertahap).
  6. Prosedur backup/restore PostgreSQL & volume `tdlib_sessions`, serta playbook penanganan insiden (`FLOOD_WAIT`, `PEER_FLOOD`, `SESSION_REVOKED`, `Perlu Dicek`).

- [ ] **Step 1: Create `scripts/verify_stage4_deployment.sh` and `docs/runbooks/vps-deploy-and-limited-release.md`**

Write both files cleanly with LF line endings for `scripts/verify_stage4_deployment.sh` (`#!/usr/bin/env bash`, `set -euo pipefail`).

- [ ] **Step 2: Validate shell script syntax (if `bash` available via Git Bash) and re-run complete verification suites**

Run:
- `Push-Location apps/web; php artisan test; npm.cmd run build; Pop-Location`
- `services\tdlib-service\.venv\Scripts\pytest.exe services/tdlib-service/tests -q`

Expected: All tests pass, Vite build clean, working tree ready for final whole-branch review.

- [ ] **Step 3: Commit**

```bash
git add scripts/verify_stage4_deployment.sh docs/runbooks/vps-deploy-and-limited-release.md
git commit -m "docs(release): add Stage-4 VPS verification script and limited-release runbook"
```
