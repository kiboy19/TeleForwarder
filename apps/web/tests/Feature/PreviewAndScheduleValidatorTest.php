<?php

namespace Tests\Feature;

use App\Models\TelegramAccount;
use App\Models\User;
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

        $utc = $validator->parseWibToUtc('2026-12-01T17:10', $nowUtc);
        $this->assertSame('2026-12-01 10:10:00', $utc->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $utc->timezoneName);

        try {
            $validator->parseWibToUtc('2026-12-01T17:01', $nowUtc);
            $this->fail('Expected ValidationException for <2m schedule');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('scheduled_for_wib', $e->errors());
        }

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

        $this->get("/previews/{$acc->id}/55001")->assertRedirect('/login');

        $res = $this->actingAs($owner)->get("/previews/{$acc->id}/55001")->assertOk();
        $this->assertStringContainsString('private', (string) $res->headers->get('Cache-Control'));

        Storage::disk('local')->put('previews/draft/stale.jpg', 'old');
        $staleFull = Storage::disk('local')->path('previews/draft/stale.jpg');
        touch($staleFull, time() - (25 * 3600));

        $this->artisan('rajahemat:prune-previews')->assertExitCode(0);
        $this->assertFalse(Storage::disk('local')->exists('previews/draft/stale.jpg'));
    }
}
