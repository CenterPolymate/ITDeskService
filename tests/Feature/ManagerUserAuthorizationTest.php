<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Manager (Tier 3) เลื่อนขั้น/ลดบทบาทได้อย่างเดียว และห้ามแตะบัญชี Administrator/Manager (Go-Live Audit H1)
 */
class ManagerUserAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        Company::create(['name' => 'Acme Corp', 'sla_type' => '8x5', 'is_active' => true]);
        $this->manager = User::factory()->create(['role' => 'manager']);
        $this->team = Team::create(['name' => 'Test Team A', 'code' => 'TST-A', 'manager_id' => $this->manager->id, 'is_active' => true]);
    }

    private function teamTechnician(array $attributes = []): User
    {
        $technician = User::factory()->create(array_merge(['role' => 'technician'], $attributes));
        $this->team->members()->attach($technician->id);

        return $technician;
    }

    public function test_manager_cannot_demote_or_edit_administrator(): void
    {
        $admin = User::factory()->create(['role' => 'administrator', 'email' => 'admin@example.com']);

        $this->actingAs($this->manager)->get(route('users.edit', $admin->id))->assertForbidden();
        $this->actingAs($this->manager)
            ->put(route('users.update', $admin->id), ['role' => 'helpdesk'])
            ->assertForbidden();

        $this->assertSame('administrator', $admin->fresh()->role);
    }

    public function test_manager_cannot_manage_other_manager(): void
    {
        $otherManager = User::factory()->create(['role' => 'manager']);

        $this->actingAs($this->manager)
            ->put(route('users.update', $otherManager->id), ['role' => 'user'])
            ->assertForbidden();
        $this->actingAs($this->manager)
            ->post(route('users.force_reset_password', $otherManager->id))
            ->assertForbidden();

        $this->assertSame('manager', $otherManager->fresh()->role);
    }

    public function test_manager_cannot_grant_manager_or_administrator_role(): void
    {
        $technician = User::factory()->create(['role' => 'technician']);

        foreach (['manager', 'administrator'] as $role) {
            $this->actingAs($this->manager)
                ->put(route('users.update', $technician->id), ['role' => $role])
                ->assertSessionHasErrors('role');
        }

        $this->assertSame('technician', $technician->fresh()->role);
    }

    public function test_manager_can_only_change_role_not_credentials_or_status(): void
    {
        $technician = $this->teamTechnician([
            'role' => 'technician',
            'email' => 'tech@example.com',
            'name' => 'Original Tech',
            'is_active' => true,
        ]);

        $this->actingAs($this->manager)->put(route('users.update', $technician->id), [
            'name' => 'Hijacked',
            'email' => 'attacker@example.com',
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
            'role' => 'helpdesk',
            'company' => 'Acme Corp',
        ])->assertRedirect(route('users.index'));

        $fresh = $technician->fresh();
        $this->assertSame('helpdesk', $fresh->role);
        $this->assertSame('tech@example.com', $fresh->email);
        $this->assertSame('Original Tech', $fresh->name);
        $this->assertTrue($fresh->is_active);
        $this->assertFalse(Hash::check('NewPassword123!', $fresh->password));
    }

    public function test_manager_can_demote_technician_to_user(): void
    {
        $technician = $this->teamTechnician();

        $this->actingAs($this->manager)
            ->put(route('users.update', $technician->id), ['role' => 'user'])
            ->assertRedirect(route('users.index'));

        $this->assertSame('user', $technician->fresh()->role);
        $this->assertSame(0, $technician->teams()->count());
    }

    public function test_manager_cannot_change_role_of_staff_outside_managed_teams(): void
    {
        $otherManager = User::factory()->create(['role' => 'manager']);
        $otherTeam = Team::create(['name' => 'Test Team B', 'code' => 'TST-B', 'manager_id' => $otherManager->id, 'is_active' => true]);
        $outsider = User::factory()->create(['role' => 'technician']);
        $otherTeam->members()->attach($outsider->id);
        $noTeam = User::factory()->create(['role' => 'helpdesk']);

        foreach ([$outsider, $noTeam] as $target) {
            $this->actingAs($this->manager)
                ->put(route('users.update', $target->id), ['role' => 'user'])
                ->assertForbidden();
        }

        $this->assertSame('technician', $outsider->fresh()->role);
        $this->assertSame('helpdesk', $noTeam->fresh()->role);
    }

    public function test_manager_cannot_create_or_delete_it_users(): void
    {
        $technician = User::factory()->create(['role' => 'technician']);

        $this->actingAs($this->manager)->get(route('users.create'))->assertForbidden();
        $this->actingAs($this->manager)->post(route('users.store'), [
            'name' => 'New Staff',
            'email' => 'new@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'helpdesk',
            'company' => 'Acme Corp',
        ])->assertForbidden();
        $this->actingAs($this->manager)->delete(route('users.destroy', $technician->id))->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'new@example.com']);
        $this->assertDatabaseHas('users', ['id' => $technician->id, 'is_active' => true]);
    }

    public function test_manager_can_send_reset_link_to_technician(): void
    {
        $technician = User::factory()->create(['role' => 'technician']);

        $this->actingAs($this->manager)
            ->post(route('users.force_reset_password', $technician->id))
            ->assertSessionHas('success');
    }

    public function test_administrator_keeps_full_edit_rights(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $technician = User::factory()->create(['role' => 'technician', 'email' => 'tech@example.com']);

        $this->actingAs($admin)->put(route('users.update', $technician->id), [
            'name' => 'Renamed Tech',
            'email' => 'tech2@example.com',
            'role' => 'manager',
            'company' => 'Acme Corp',
            'is_active' => '1',
        ])->assertRedirect(route('users.index'));

        $fresh = $technician->fresh();
        $this->assertSame('manager', $fresh->role);
        $this->assertSame('tech2@example.com', $fresh->email);
        $this->assertSame('Renamed Tech', $fresh->name);
    }
}
