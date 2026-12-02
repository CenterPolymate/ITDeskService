<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\HelpdeskCase;
use App\Models\Team;
use App\Models\User;
use App\Notifications\PromotedToItStaffNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Promote ผู้ใช้ทั่วไปเป็นทีมงาน IT (เฉพาะ Administrator และ Manager)
 */
class PromoteUserTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = User::factory()->create(['role' => 'manager']);
        $this->team = Team::create(['name' => 'Promote Test Team', 'code' => 'PRM-A', 'manager_id' => $this->manager->id, 'is_active' => true]);
    }

    private function normalUser(array $attributes = []): User
    {
        return User::factory()->create(array_merge(['role' => 'user', 'is_active' => true], $attributes));
    }

    public function test_manager_can_promote_user_to_technician_in_managed_team(): void
    {
        Notification::fake();
        $target = $this->normalUser();

        $this->actingAs($this->manager)
            ->post(route('normal_users.promote', $target->id), ['role' => 'technician', 'team_id' => $this->team->id])
            ->assertSessionHas('success');

        $this->assertSame('technician', $target->fresh()->role);
        $this->assertTrue($this->team->members()->where('users.id', $target->id)->exists());
        Notification::assertSentTo($target, PromotedToItStaffNotification::class);

        $log = AuditLog::where('action', 'PROMOTE')->firstOrFail();
        $this->assertSame($this->manager->id, $log->user_id);
        $this->assertSame($target->id, $log->target_id);
        $this->assertSame('user', $log->old_values['role']);
        $this->assertSame('technician', $log->changes['role']);
        $this->assertSame('Promote Test Team', $log->changes['team']);
        $this->assertSame(1, AuditLog::count());
    }

    public function test_manager_can_promote_user_to_helpdesk_without_team(): void
    {
        Notification::fake();
        $target = $this->normalUser();

        $this->actingAs($this->manager)
            ->post(route('normal_users.promote', $target->id), ['role' => 'helpdesk'])
            ->assertSessionHas('success');

        $this->assertSame('helpdesk', $target->fresh()->role);
    }

    public function test_manager_cannot_promote_to_manager_or_administrator(): void
    {
        $target = $this->normalUser();

        foreach (['manager', 'administrator'] as $role) {
            $this->actingAs($this->manager)
                ->post(route('normal_users.promote', $target->id), ['role' => $role])
                ->assertSessionHasErrors('role');
        }

        $this->assertSame('user', $target->fresh()->role);
    }

    public function test_manager_cannot_promote_into_team_they_do_not_manage(): void
    {
        $otherManager = User::factory()->create(['role' => 'manager']);
        $otherTeam = Team::create(['name' => 'Other Team', 'code' => 'PRM-B', 'manager_id' => $otherManager->id, 'is_active' => true]);
        $target = $this->normalUser();

        $this->actingAs($this->manager)
            ->post(route('normal_users.promote', $target->id), ['role' => 'technician', 'team_id' => $otherTeam->id])
            ->assertSessionHasErrors('team_id');

        $this->assertSame('user', $target->fresh()->role);
    }

    public function test_technician_promotion_requires_team(): void
    {
        $target = $this->normalUser();

        $this->actingAs($this->manager)
            ->post(route('normal_users.promote', $target->id), ['role' => 'technician'])
            ->assertSessionHasErrors('team_id');
    }

    public function test_administrator_can_promote_to_any_role_and_any_team(): void
    {
        Notification::fake();
        $admin = User::factory()->create(['role' => 'administrator']);
        $target = $this->normalUser();
        $other = $this->normalUser();

        $this->actingAs($admin)
            ->post(route('normal_users.promote', $target->id), ['role' => 'technician', 'team_id' => $this->team->id])
            ->assertSessionHas('success');
        $this->actingAs($admin)
            ->post(route('normal_users.promote', $other->id), ['role' => 'manager'])
            ->assertSessionHas('success');

        $this->assertSame('technician', $target->fresh()->role);
        $this->assertSame('manager', $other->fresh()->role);
    }

    public function test_user_with_open_ticket_cannot_be_promoted(): void
    {
        $target = $this->normalUser();
        HelpdeskCase::create([
            'ticket_no' => 'IT-202612-0900',
            'title' => 'เครื่องเปิดไม่ติด',
            'description' => 'เปิดเครื่องไม่ได้',
            'category' => 'Hardware',
            'priority' => 'medium',
            'status' => 'pending',
            'user_id' => $target->id,
            'requester_name' => $target->name,
            'requester_email' => $target->email,
            'requester_phone' => '0811111111',
            'location' => 'ชั้น 1',
        ]);

        $this->actingAs($this->manager)
            ->post(route('normal_users.promote', $target->id), ['role' => 'helpdesk'])
            ->assertSessionHas('error');

        $this->assertSame('user', $target->fresh()->role);
        $this->assertSame(0, AuditLog::where('action', 'PROMOTE')->count());
    }

    public function test_inactive_or_unverified_user_cannot_be_promoted(): void
    {
        $inactive = $this->normalUser(['is_active' => false]);
        $unverified = $this->normalUser(['email_verified_at' => null]);

        foreach ([$inactive, $unverified] as $target) {
            $this->actingAs($this->manager)
                ->post(route('normal_users.promote', $target->id), ['role' => 'helpdesk'])
                ->assertSessionHas('error');

            $this->assertSame('user', $target->fresh()->role);
        }
    }

    public function test_helpdesk_and_regular_users_cannot_promote(): void
    {
        $target = $this->normalUser();

        foreach (['helpdesk', 'technician', 'user'] as $role) {
            $actor = User::factory()->create(['role' => $role]);

            $this->actingAs($actor)
                ->post(route('normal_users.promote', $target->id), ['role' => 'helpdesk'])
                ->assertForbidden();
        }

        $this->assertSame('user', $target->fresh()->role);
    }

    public function test_only_regular_users_can_be_promoted(): void
    {
        $technician = User::factory()->create(['role' => 'technician']);

        $this->actingAs($this->manager)
            ->post(route('normal_users.promote', $technician->id), ['role' => 'helpdesk'])
            ->assertNotFound();
    }
}
