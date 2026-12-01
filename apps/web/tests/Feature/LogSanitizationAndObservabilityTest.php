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

        // Invalid/unsafe incoming X-Request-Id is replaced by a clean UUID
        $unsafe = "bad\r\nid with spaces";
        $resUnsafe = $this->withHeader('X-Request-Id', $unsafe)->get('/login');
        $this->assertNotSame($unsafe, $resUnsafe->headers->get('X-Request-Id'));
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/i', (string) $resUnsafe->headers->get('X-Request-Id'));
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
            message: 'Auth error phone_number=+6281234567890 code=998877 password=My2FaSecret! X-Internal-Token: tok_int_999 Bearer tok_super_secret',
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
        $this->assertStringNotContainsString('tok_int_999', $sanitized->message);
        $this->assertStringNotContainsString('tok_super_secret', $sanitized->message);
        $this->assertSame('[REDACTED]', $sanitized->context['code']);
        $this->assertSame('[REDACTED]', $sanitized->context['password']);
        $this->assertSame('[REDACTED]', $sanitized->context['encryption_key_b64']);
        $this->assertSame('[REDACTED]', $sanitized->context['nested']['x-internal-token']);
        $this->assertSame(42, $sanitized->context['nested']['dispatch_id']);
    }
}
