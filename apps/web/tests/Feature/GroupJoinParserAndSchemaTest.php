<?php

namespace Tests\Feature;

use App\Models\GroupJoinBatch;
use App\Models\GroupJoinItem;
use App\Models\TelegramAccount;
use App\Services\TdlibClient;
use App\Services\TelegramErrorPolicy;
use App\Services\TelegramLinkParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class GroupJoinParserAndSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_link_parser_normalizes_and_deduplicates_public_and_invite_links(): void
    {
        $parser = new TelegramLinkParser();

        $raw = implode("\n", [
            '',
            '  https://t.me/LPM_Rajahemat/  ',
            '@lpm_rajahemat',
            'http://telegram.me/Lpm_Rajahemat',
            'https://t.me/+AbCdEf123456',
            't.me/+AbCdEf123456',
            'https://t.me/+abcdef123456', // different case -> distinct invite hash!
            'https://t.me/joinchat/XyZ987654',
            '   ',
        ]);

        $result = $parser->parse($raw, maxLinks: 30);

        $this->assertSame(3, $result['duplicates_removed']);
        $this->assertCount(4, $result['items']);

        $this->assertSame('public_username', $result['items'][0]['link_kind']);
        $this->assertSame('https://t.me/lpm_rajahemat', $result['items'][0]['normalized_link']);

        $this->assertSame('invite_link', $result['items'][1]['link_kind']);
        $this->assertSame('https://t.me/+AbCdEf123456', $result['items'][1]['normalized_link']);

        $this->assertSame('invite_link', $result['items'][2]['link_kind']);
        $this->assertSame('https://t.me/+abcdef123456', $result['items'][2]['normalized_link']);

        $this->assertSame('invite_link', $result['items'][3]['link_kind']);
        $this->assertSame('https://t.me/joinchat/XyZ987654', $result['items'][3]['normalized_link']);
    }

    public function test_link_parser_rejects_invalid_lines_and_exceeding_batch_limit(): void
    {
        $parser = new TelegramLinkParser();

        try {
            $parser->parse("https://t.me/valid_group\nhttps://google.com/not-telegram\nhttps://t.me/group/12345", 30);
            $this->fail('Expected ValidationException for invalid lines');
        } catch (ValidationException $e) {
            $msg = implode(' ', $e->errors()['links'] ?? []);
            $this->assertStringContainsString('baris 2', strtolower($msg));
        }

        // Exceeding max 30 unique links
        $tooMany = implode("\n", array_map(fn ($i) => "https://t.me/lpm_group_{$i}", range(1, 31)));
        $this->expectException(ValidationException::class);
        $parser->parse($tooMany, 30);
    }

    public function test_schema_models_tdlib_client_and_error_policy_work_together(): void
    {
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok',
        ]);

        $acc = TelegramAccount::create([
            'label' => 'Akun Join',
            'auth_status' => 'ready',
            'telegram_user_id' => 7001,
            'session_key_encrypted' => 'k1',
        ]);

        $batch = GroupJoinBatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'total_links' => 1,
            'total_accounts' => 1,
        ]);

        $item = GroupJoinItem::create([
            'group_join_batch_id' => $batch->id,
            'telegram_account_id' => $acc->id,
            'raw_link' => 'https://t.me/+Hash123',
            'normalized_link' => 'https://t.me/+Hash123',
            'link_kind' => 'invite_link',
            'status' => 'pending',
        ]);

        $this->assertSame($batch->id, $item->batch->id);
        $this->assertSame($acc->id, $item->account->id);
        $this->assertSame(1, $acc->groupJoinItems()->count());

        Http::fake([
            "*/accounts/{$acc->id}/chats/join-link" => Http::response([
                'outcome' => 'joined',
                'chat_id' => -100999111,
                'chat_title' => 'LPM Test',
                'is_forum' => false,
                'error_code' => null,
            ], 200),
        ]);

        $res = app(TdlibClient::class)->joinByLink($acc->id, 'https://t.me/+Hash123', 'invite_link');
        $this->assertSame('joined', $res['outcome']);
        $this->assertSame(-100999111, $res['chat_id']);

        $policy = app(TelegramErrorPolicy::class);
        $this->assertStringContainsString('kedaluwarsa', strtolower($policy->humanMessage('INVITE_HASH_EXPIRED')));
        $this->assertStringContainsString('batas', strtolower($policy->humanMessage('CHANNELS_TOO_MUCH')));
        $this->assertStringContainsString('bukan grup', strtolower($policy->humanMessage('NOT_A_GROUP')));
    }
}
