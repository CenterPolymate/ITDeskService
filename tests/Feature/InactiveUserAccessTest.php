<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * บัญชีที่ถูกระงับ (is_active = false) ต้องเข้าใช้งานระบบไม่ได้ (Go-Live Audit C3)
 */
class InactiveUserAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_inactive_user_cannot_login(): void
    {
        $user = User::factory()->create(['email' => 'suspended@example.com', 'is_active' => false]);

        $response = $this->post('/login', ['email' => $user->email, 'password' => 'password']);

        $this->assertGuest();
        $response->assertSessionHasErrors(['login' => 'บัญชีนี้ถูกระงับการใช้งาน กรุณาติดต่อผู้ดูแลระบบ']);
        $this->assertNull($user->fresh()->last_login_at);
    }

    public function test_inactive_user_with_wrong_password_gets_generic_error(): void
    {
        $user = User::factory()->create(['email' => 'suspended@example.com', 'is_active' => false]);

        $response = $this->post('/login', ['email' => $user->email, 'password' => 'wrong-password']);

        $this->assertGuest();
        $response->assertSessionHasErrors(['login' => trans('auth.failed')]);
    }

    public function test_active_user_can_still_login(): void
    {
        $user = User::factory()->create(['email' => 'active@example.com']);

        $this->post('/login', ['email' => $user->email, 'password' => 'password']);

        $this->assertAuthenticatedAs($user);
    }

    public function test_existing_session_is_terminated_after_deactivation(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('dashboard'))->assertOk();

        $user->update(['is_active' => false]);

        $this->actingAs($user->fresh())
            ->get(route('dashboard'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }
}
