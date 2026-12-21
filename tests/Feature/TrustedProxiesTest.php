<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TrustedProxiesTest extends TestCase
{
    public function createApplication()
    {
        $_ENV['TRUSTED_PROXIES'] = $_SERVER['TRUSTED_PROXIES'] = '*';

        return parent::createApplication();
    }

    protected function tearDown(): void
    {
        unset($_ENV['TRUSTED_PROXIES'], $_SERVER['TRUSTED_PROXIES']);
        parent::tearDown();
    }

    public function test_client_ip_is_the_visitor_behind_cloudflare_not_the_edge(): void
    {
        Route::get('/_ip', fn (Request $request) => $request->ip());

        // Visitor -> Cloudflare edge -> Render's internal hop -> app; the left entry is forged.
        $this->withServerVariables(['REMOTE_ADDR' => '10.20.0.5'])
            ->withHeaders(['X-Forwarded-For' => '1.2.3.4, 27.50.14.187, 172.70.1.1'])
            ->get('/_ip')
            ->assertSee('27.50.14.187');
    }
}
