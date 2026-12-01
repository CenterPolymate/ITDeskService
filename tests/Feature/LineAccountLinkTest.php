<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * การผูกบัญชี LINE ต้องยืนยันตัวตนด้วย LIFF ID Token และป้องกันการเดารหัสผ่าน (Go-Live Audit H4, H5)
 */
class LineAccountLinkTest extends TestCase
{
    use RefreshDatabase;

    private const VERIFY_URL = 'https://api.line.me/oauth2/v2.1/verify';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.line.login_channel_id' => '1234567890',
            'services.line.liff_id' => '1234567890-abcdefgh',
        ]);
    }

    private function fakeLineVerify(?string $sub, int $status = 200): void
    {
        Http::fake([
            self::VERIFY_URL => Http::response($sub ? ['sub' => $sub, 'aud' => '1234567890'] : ['error' => 'invalid_request'], $status),
        ]);
    }

    private function link(array $payload)
    {
        return $this->postJson('/line/link-account', array_merge([
            'email' => 'user@example.com',
            'password' => 'password',
            'id_token' => 'valid-id-token',
        ], $payload));
    }

    public function test_links_line_user_id_from_verified_id_token(): void
    {
        $user = User::factory()->create(['email' => 'user@example.com']);
        $this->fakeLineVerify('U-verified-line-user');

        $this->link([])->assertOk()->assertJson(['success' => true]);

        $this->assertSame('U-verified-line-user', $user->fresh()->line_user_id);
        Http::assertSent(fn ($request) => $request->url() === self::VERIFY_URL
            && $request['client_id'] === '1234567890'
            && $request['id_token'] === 'valid-id-token');
    }

    public function test_client_supplied_line_user_id_is_ignored(): void
    {
        $user = User::factory()->create(['email' => 'user@example.com']);
        $this->fakeLineVerify('U-verified-line-user');

        $this->link(['line_user_id' => 'U-spoofed-victim'])->assertOk();

        $this->assertSame('U-verified-line-user', $user->fresh()->line_user_id);
    }

    public function test_rejects_invalid_id_token(): void
    {
        $user = User::factory()->create(['email' => 'user@example.com']);
        $this->fakeLineVerify(null, 400);

        $this->link([])->assertStatus(422)->assertJson(['success' => false]);

        $this->assertNull($user->fresh()->line_user_id);
    }

    public function test_rejects_linking_when_login_channel_is_not_configured(): void
    {
        config(['services.line.login_channel_id' => '']);
        $user = User::factory()->create(['email' => 'user@example.com']);
        Http::fake();

        $this->link([])->assertStatus(422);

        $this->assertNull($user->fresh()->line_user_id);
        Http::assertNothingSent();
    }

    public function test_rejects_wrong_password(): void
    {
        $user = User::factory()->create(['email' => 'user@example.com']);
        $this->fakeLineVerify('U-verified-line-user');

        $this->link(['password' => 'wrong-password'])->assertStatus(401);

        $this->assertNull($user->fresh()->line_user_id);
    }

    public function test_rejects_suspended_account(): void
    {
        $user = User::factory()->create(['email' => 'user@example.com', 'is_active' => false]);
        $this->fakeLineVerify('U-verified-line-user');

        $this->link([])->assertForbidden();

        $this->assertNull($user->fresh()->line_user_id);
    }

    public function test_relinking_moves_line_account_from_previous_user(): void
    {
        $previous = User::factory()->create(['line_user_id' => 'U-verified-line-user']);
        $user = User::factory()->create(['email' => 'user@example.com']);
        $this->fakeLineVerify('U-verified-line-user');

        $this->link([])->assertOk();

        $this->assertNull($previous->fresh()->line_user_id);
        $this->assertSame('U-verified-line-user', $user->fresh()->line_user_id);
    }

    public function test_link_endpoint_is_rate_limited(): void
    {
        User::factory()->create(['email' => 'user@example.com']);
        $this->fakeLineVerify('U-verified-line-user');

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->link(['password' => 'wrong-password'])->assertStatus(401);
        }

        $this->link(['password' => 'wrong-password'])->assertStatus(429);
    }

    public function test_liff_page_reads_liff_id_from_config(): void
    {
        $this->get('/line/link-account')
            ->assertOk()
            ->assertSee('1234567890-abcdefgh', false);
    }
}
