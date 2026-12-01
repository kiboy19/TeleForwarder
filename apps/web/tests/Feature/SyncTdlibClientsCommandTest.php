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
