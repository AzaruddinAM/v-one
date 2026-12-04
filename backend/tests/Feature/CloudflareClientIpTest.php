<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CloudflareClientIpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Route::get('/api/_test/ip', fn (Request $r) => ['ip' => $r->ip()]);
    }

    #[Test]
    public function the_visitor_ip_comes_from_cloudflare_when_present(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
            ->withHeaders([
                'CF-Connecting-IP' => '203.0.113.9',
                // spoofed entry from the visitor, then Cloudflare's edge appended by Hostinger
                'X-Forwarded-For' => '1.2.3.4, 203.0.113.9, 172.70.1.1',
            ])
            ->getJson('/api/_test/ip')
            ->assertOk()->assertJson(['ip' => '203.0.113.9']);
    }

    #[Test]
    public function an_invalid_cloudflare_header_is_ignored(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->withHeaders(['CF-Connecting-IP' => 'not-an-ip'])
            ->getJson('/api/_test/ip')
            ->assertOk()->assertJson(['ip' => '198.51.100.7']);
    }

    #[Test]
    public function without_cloudflare_the_ip_is_unchanged(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->getJson('/api/_test/ip')
            ->assertOk()->assertJson(['ip' => '198.51.100.7']);
    }
}
