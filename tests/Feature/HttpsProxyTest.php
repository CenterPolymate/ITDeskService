<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * รองรับ https หลัง Proxy ของ CloudPanel (Nginx → Varnish → Nginx) โดยเชื่อเฉพาะ Proxy ภายในเครื่อง
 */
class HttpsProxyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/__proxy-probe', fn () => [
            'secure' => request()->isSecure(),
            'ip' => request()->ip(),
            'host' => request()->getHost(),
        ]);
    }

    protected function tearDown(): void
    {
        URL::forceScheme(null);

        parent::tearDown();
    }

    public function test_local_proxy_forwarded_https_and_client_ip_are_trusted(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeaders([
                'X-Forwarded-Proto' => 'https',
                'X-Forwarded-For' => '192.168.99.50',
            ])
            ->getJson('/__proxy-probe')
            ->assertJson(['secure' => true, 'ip' => '192.168.99.50']);
    }

    public function test_forwarded_headers_from_other_hosts_are_ignored(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.99.77'])
            ->withHeaders([
                'X-Forwarded-Proto' => 'https',
                'X-Forwarded-For' => '10.0.0.1',
            ])
            ->getJson('/__proxy-probe')
            ->assertJson(['secure' => false, 'ip' => '192.168.99.77']);
    }

    public function test_forwarded_host_is_never_trusted(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeaders(['X-Forwarded-Host' => 'attacker.example'])
            ->getJson('/__proxy-probe')
            ->assertJsonMissing(['host' => 'attacker.example']);
    }

    public function test_generated_urls_use_https_when_app_url_is_https(): void
    {
        config(['app.url' => 'https://itdeskservice-demo.com']);
        $this->app->getProvider(AppServiceProvider::class)->boot();

        $this->assertStringStartsWith('https://', route('login'));
    }

    public function test_generated_urls_keep_http_when_app_url_is_http(): void
    {
        URL::forceScheme(null);
        config(['app.url' => 'http://192.168.99.206:8000']);
        $this->app->getProvider(AppServiceProvider::class)->boot();

        $this->assertStringStartsWith('http://', route('login'));
    }
}
