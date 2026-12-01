<?php

namespace Tests\Feature;

use App\Logging\RedactSensitiveProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Tests\TestCase;

class Stage4ReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_c1_stderr_redacts_psr3_placeholder_secrets_before_interpolation(): void
    {
        $processors = config('logging.channels.stderr.processors');
        $this->assertIsArray($processors);
        $redactIndex = array_search(RedactSensitiveProcessor::class, $processors, true);
        $psrIndex = array_search(\Monolog\Processor\PsrLogMessageProcessor::class, $processors, true);
        $this->assertIsInt($redactIndex);
        $this->assertIsInt($psrIndex);
        $this->assertLessThan($psrIndex, $redactIndex, 'RedactSensitiveProcessor must run before PsrLogMessageProcessor');

        // Exercise the actual configured stderr Monolog logger with a TestHandler attached
        $logger = Log::channel('stderr')->getLogger();
        $capture = new TestHandler();
        $capture->setFormatter(new JsonFormatter());
        $logger->pushHandler($capture);

        Log::channel('stderr')->error('OTP failed for {phone_number} with {code} and {password}', [
            'phone_number' => '+6281234567890',
            'code' => '998877',
            'password' => 'Super2FASecret!',
        ]);

        $records = $capture->getRecords();
        $this->assertNotEmpty($records);
        $formatted = (string) $records[count($records) - 1]->formatted;
        $this->assertStringNotContainsString('+6281234567890', $formatted);
        $this->assertStringNotContainsString('998877', $formatted);
        $this->assertStringNotContainsString('Super2FASecret!', $formatted);
    }

    public function test_i1_caddyfile_blocks_index_php_and_internal_paths_and_smoke_script_checks_bypass(): void
    {
        $caddyfile = (string) file_get_contents(base_path('../../docker/caddy/Caddyfile'));
        $this->assertStringContainsString('/index.php/*', $caddyfile);
        $this->assertStringContainsString('/internal/*', $caddyfile);
        $this->assertStringContainsString('403', $caddyfile);

        $script = (string) file_get_contents(base_path('../../scripts/verify_stage4_deployment.sh'));
        $this->assertStringContainsString('/index.php/internal/tdlib/events', $script);
    }

    public function test_i2_runbook_passes_email_to_create_owner_and_migrates_before_full_stack_start(): void
    {
        $runbook = (string) file_get_contents(base_path('../../docs/runbooks/vps-deploy-and-limited-release.md'));
        $this->assertMatchesRegularExpression('/rajahemat:create-owner\s+\S+@\S+/', $runbook);
        $migratePos = strpos($runbook, 'php artisan migrate --force');
        $fullUpPos = strpos($runbook, 'docker compose up -d' . "\n");
        if ($fullUpPos === false) {
            $fullUpPos = strpos($runbook, "docker compose up -d\r\n");
        }
        $this->assertIsInt($migratePos);
        $this->assertIsInt($fullUpPos);
        $this->assertLessThan($fullUpPos, $migratePos, 'Database migration must run before starting worker/scheduler stack');
    }

    public function test_i3_php_redactor_scrubs_inline_json_and_env_var_secret_names(): void
    {
        $processor = new RedactSensitiveProcessor();
        $record = new LogRecord(
            datetime: new \DateTimeImmutable(),
            channel: 'production',
            level: Level::Error,
            message: 'Payload {"password":"JsonSecret99","code":"112233","encryption_key_b64":"b64val=="} TDLIB_INTERNAL_TOKEN=tok_env_999 POSTGRES_PASSWORD=pg_secret_888 APP_KEY=base64:appkey123',
            context: [
                'tdlib_webhook_secret' => 'whsec_env_777',
                'cookie' => 'laravel_session=abc',
            ],
        );

        $sanitized = $processor($record);

        $this->assertStringNotContainsString('JsonSecret99', $sanitized->message);
        $this->assertStringNotContainsString('112233', $sanitized->message);
        $this->assertStringNotContainsString('b64val==', $sanitized->message);
        $this->assertStringNotContainsString('tok_env_999', $sanitized->message);
        $this->assertStringNotContainsString('pg_secret_888', $sanitized->message);
        $this->assertStringNotContainsString('base64:appkey123', $sanitized->message);
        $this->assertSame('[REDACTED]', $sanitized->context['tdlib_webhook_secret']);
        $this->assertSame('[REDACTED]', $sanitized->context['cookie']);
    }

    public function test_i4_smoke_script_avoids_sigpipe_grep_q_on_large_logs(): void
    {
        $script = (string) file_get_contents(base_path('../../scripts/verify_stage4_deployment.sh'));
        $this->assertStringNotContainsString('echo "${LOGS}" | grep -Fq', $script);
        $this->assertStringContainsString('grep -Fc --', $script);
    }

    public function test_i5_trusted_proxies_uses_config_file_and_compose_forwards_tunable_rajahemat_env(): void
    {
        $this->assertFileExists(config_path('trustedproxy.php'));
        $this->assertSame('*', config('trustedproxy.proxies'));

        $bootstrap = (string) file_get_contents(base_path('bootstrap/app.php'));
        $this->assertStringNotContainsString("env('TRUSTED_PROXIES'", $bootstrap);

        $compose = (string) file_get_contents(base_path('../../docker-compose.yml'));
        $this->assertStringContainsString('RAJAHEMAT_PACING_IMMEDIATE_MIN_SEC', $compose);
        $this->assertStringContainsString('RAJAHEMAT_DISPLAY_TIMEZONE', $compose);
        $this->assertStringContainsString('TDLIB_REQUEST_TIMEOUT_SECONDS', $compose);
    }
}
