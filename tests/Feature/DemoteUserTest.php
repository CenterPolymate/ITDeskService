<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Team;
use App\Models\User;
use App\Notifications\DemotedFromItStaffNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * ลดบทบาททีมงาน IT กลับเป็นผู้ใช้ทั่วไป (Administrator ทุกคน / Manager เฉพาะทีมที่กำกับดูแล)
 */
class DemoteUserTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = User::factory()->create(['role' => 'manager']);
        $this->team = Team::create(['name' => 'Demote Test Team', 'code' => 'DMT-A', 'manager_id' => $this->manager->id, 'is_active' => true]);
    }

    private function teamMember(string $role = 'technician'): User
    {
        $user = User::factory()->create(['role' => $role]);
        $this->team->members()->attach($user->id);

        return $user;
    }

    public function test_manager_can_demote_member_of_managed_team_and_it_is_audited_and_notified(): void
    {
        Notification::fake();
        $target = $this->teamMember();

        $this->actingAs($this->manager)
            ->post(route('users.demote', $target->id))
            ->assertRedirect(route('users.index'))
            ->assertSessionHas('success');

        $this->assertSame('user', $target->fresh()->role);
        $this->assertSame(0, $target->teams()->count());
        Notification::assertSentTo($target, DemotedFromItStaffNotification::class);

        $log = AuditLog::where('action', 'DEMOTE')->firstOrFail();
        $this->assertSame($this->manager->id, $log->user_id);
        $this->assertSame($target->id, $log->target_id);
        $this->assertSame('technician', $log->old_values['role']);
        $this->assertSame(['Demote Test Team'], $log->changes['teams_removed']);
        $this->assertSame(1, AuditLog::count());
    }

    public function test_manager_can_demote_helpdesk_in_managed_team(): void
    {
        Notification::fake();
        $target = $this->teamMember('helpdesk');

        $this->actingAs($this->manager)->post(route('users.demote', $target->id))->assertSessionHas('success');

        $this->assertSame('user', $target->fresh()->role);
    }

    public function test_manager_cannot_demote_staff_outside_managed_teams(): void
    {
        $otherManager = User::factory()->create(['role' => 'manager']);
        $otherTeam = Team::create(['name' => 'Other Demote Team', 'code' => 'DMT-B', 'manager_id' => $otherManager->id, 'is_active' => true]);
        $outsider = User::factory()->create(['role' => 'technician']);
        $otherTeam->members()->attach($outsider->id);
        $noTeam = User::factory()->create(['role' => 'helpdesk']);

        foreach ([$outsider, $noTeam] as $target) {
            $this->actingAs($this->manager)->post(route('users.demote', $target->id))->assertForbidden();
        }

        $this->assertSame('technician', $outsider->fresh()->role);
        $this->assertSame('helpdesk', $noTeam->fresh()->role);
    }

    public function test_manager_cannot_demote_manager_or_administrator(): void
    {
        $otherManager = User::factory()->create(['role' => 'manager']);
        $admin = User::factory()->create(['role' => 'administrator']);

        foreach ([$otherManager, $admin] as $target) {
            $this->actingAs($this->manager)->post(route('users.demote', $target->id))->assertForbidden();
        }

        $this->assertSame('manager', $otherManager->fresh()->role);
        $this->assertSame('administrator', $admin->fresh()->role);
    }

    public function test_administrator_can_demote_any_it_staff_and_clears_team_manager(): void
    {
        Notification::fake();
        $admin = User::factory()->create(['role' => 'administrator']);

        $this->actingAs($admin)->post(route('users.demote', $this->manager->id))->assertSessionHas('success');

        $this->assertSame('user', $this->manager->fresh()->role);
        $this->assertNull($this->team->fresh()->manager_id);
    }

    public function test_administrator_cannot_demote_self(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);

        $this->actingAs($admin)->post(route('users.demote', $admin->id))->assertSessionHas('error');

        $this->assertSame('administrator', $admin->fresh()->role);
    }

    public function test_regular_users_and_helpdesk_cannot_demote_and_normal_users_are_not_found(): void
    {
        $target = $this->teamMember();

        foreach (['user', 'helpdesk', 'technician'] as $role) {
            $actor = User::factory()->create(['role' => $role]);
            $this->actingAs($actor)->post(route('users.demote', $target->id))->assertForbidden();
        }

        $normal = User::factory()->create(['role' => 'user']);
        $this->actingAs($this->manager)->post(route('users.demote', $normal->id))->assertNotFound();

        $this->assertSame('technician', $target->fresh()->role);
    }
}
