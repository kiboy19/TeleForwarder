<?php

namespace Tests\Feature;

use App\Jobs\ProcessAccountJoinQueueJob;
use App\Models\GroupJoinBatch;
use App\Models\GroupJoinItem;
use App\Models\TelegramAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class GroupJoinControllerTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
    }

    public function test_guest_cannot_access_group_joins_and_owner_can_create_multi_account_batch_idempotently(): void
    {
        $this->get('/group-joins')->assertRedirect('/login');

        Queue::fake();
        $accA = TelegramAccount::create(['label' => 'Akun A', 'auth_status' => 'ready', 'telegram_user_id' => 9101, 'session_key_encrypted' => 'kA']);
        $accB = TelegramAccount::create(['label' => 'Akun B', 'auth_status' => 'ready', 'telegram_user_id' => 9102, 'session_key_encrypted' => 'kB']);
        $accPaused = TelegramAccount::create(['label' => 'Akun Jeda', 'auth_status' => 'ready', 'is_queue_paused' => true, 'session_key_encrypted' => 'kC']);

        $this->actingAs($this->owner)
            ->get('/group-joins')
            ->assertOk()
            ->assertSee('Join Grup Otomatis')
            ->assertSee('Akun A')
            ->assertSee('Akun B');

        // Paused account is rejected
        $this->actingAs($this->owner)
            ->post('/group-joins', [
                'idempotency_key' => (string) Str::uuid(),
                'account_ids' => [$accPaused->id],
                'links' => "https://t.me/+ValidInvite123\n",
            ])
            ->assertSessionHasErrors('account_ids');

        // Valid multi-account batch with duplicate link -> deduplicated + idempotent on double submit!
        $idem = (string) Str::uuid();
        $payload = [
            'idempotency_key' => $idem,
            'account_ids' => [$accA->id, $accB->id],
            'links' => "https://t.me/+InviteOne123\n@lpm_public_one\nhttps://t.me/LPM_PUBLIC_ONE\n",
        ];

        $r1 = $this->actingAs($this->owner)->post('/group-joins', $payload);
        $r2 = $this->actingAs($this->owner)->post('/group-joins', $payload);

        $r1->assertRedirect();
        $r2->assertRedirect();

        $this->assertSame(1, GroupJoinBatch::count());
        $batch = GroupJoinBatch::firstOrFail();
        $this->assertSame(2, $batch->total_links);
        $this->assertSame(2, $batch->total_accounts);
        // 2 accounts x 2 unique links = 4 items
        $this->assertSame(4, GroupJoinItem::where('group_join_batch_id', $batch->id)->count());

        // Each account gets ProcessAccountJoinQueueJob dispatched once (NOT twice on double-submit!)
        Queue::assertPushed(ProcessAccountJoinQueueJob::class, 2);
        Queue::assertPushed(ProcessAccountJoinQueueJob::class, fn ($j) => $j->accountId === $accA->id);
        Queue::assertPushed(ProcessAccountJoinQueueJob::class, fn ($j) => $j->accountId === $accB->id);

        // Detail page renders items and allows cancelling remaining pending items
        $this->actingAs($this->owner)
            ->get("/group-joins/{$batch->id}")
            ->assertOk()
            ->assertSee('https://t.me/+InviteOne123')
            ->assertSee('https://t.me/lpm_public_one')
            ->assertSee('Batalkan Sisa Menunggu');

        // Mark one item already joined, cancel remaining -> 3 pending become cancelled, joined untouched
        $firstItem = $batch->items()->orderBy('id')->firstOrFail();
        $firstItem->update(['status' => 'joined', 'resolved_chat_title' => 'LPM Sudah Join', 'completed_at' => now()->utc()]);

        $this->actingAs($this->owner)
            ->post("/group-joins/{$batch->id}/cancel-pending")
            ->assertRedirect();

        $this->assertSame('joined', $firstItem->fresh()->status);
        $this->assertSame(3, $batch->items()->where('status', 'cancelled')->count());
        $this->assertSame(0, $batch->items()->where('status', 'pending')->count());
    }
}
