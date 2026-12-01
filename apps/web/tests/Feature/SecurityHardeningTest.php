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
        $caddyPath = base_path('../../docker/caddy/Caddyfile');
        $this->assertFileExists($caddyPath);
        $caddyfile = (string) file_get_contents($caddyPath);
        $this->assertStringContainsString('/internal/*', $caddyfile);
        $this->assertStringContainsString('/index.php/*', $caddyfile);
        $this->assertStringContainsString('respond @blocked 403', $caddyfile);
        $this->assertStringContainsString('reverse_proxy web:80', $caddyfile);
        $this->assertStringContainsString('Strict-Transport-Security', $caddyfile);

        $compose = (string) file_get_contents(base_path('../../docker-compose.yml'));
        $this->assertStringContainsString('caddy:2-alpine', $compose);
        $this->assertStringContainsString('443:443', $compose);
        $this->assertStringContainsString('LOG_CHANNEL', $compose);
        $this->assertStringContainsString('TRUSTED_PROXIES', $compose);
    }
}
