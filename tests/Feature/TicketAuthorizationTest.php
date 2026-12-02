<?php

namespace Tests\Feature;

use App\Models\HelpdeskCase;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * ป้องกันการถดถอยของการตรวจสิทธิ์และสถานะใบงาน (Go-Live Audit C1, C2)
 */
class TicketAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['role' => 'user', 'email' => 'owner@example.com']);
    }

    private function createTicket(array $overrides = []): HelpdeskCase
    {
        static $sequence = 0;
        $sequence++;

        return HelpdeskCase::create(array_merge([
            'ticket_no' => 'IT-202612-'.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT),
            'title' => 'คอมพิวเตอร์เปิดไม่ติด',
            'description' => 'กดปุ่ม Power แล้วไม่มีไฟ',
            'category' => 'Other',
            'priority' => 'medium',
            'status' => 'pending',
            'user_id' => $this->owner->id,
            'requester_name' => $this->owner->name,
            'requester_email' => $this->owner->email,
            'requester_phone' => '0811111111',
            'location' => 'อาคาร A ชั้น 2',
        ], $overrides));
    }

    public function test_normal_user_cannot_triage_ticket(): void
    {
        $ticket = $this->createTicket();
        $otherUser = User::factory()->create(['role' => 'user']);

        $this->actingAs($otherUser)
            ->put(route('tickets.assign', $ticket->id), [
                'category' => 'Hardware',
                'priority' => 'low',
                'escalated_to_team' => 'None',
            ])
            ->assertForbidden();

        $this->assertSame('pending', $ticket->fresh()->status);
        $this->assertSame('medium', $ticket->fresh()->priority);
    }

    public function test_helpdesk_can_triage_ticket(): void
    {
        $ticket = $this->createTicket();
        $helpdesk = User::factory()->create(['role' => 'helpdesk']);

        $this->actingAs($helpdesk)
            ->put(route('tickets.assign', $ticket->id), [
                'category' => 'Hardware',
                'priority' => 'high',
                'escalated_to_team' => 'None',
            ])
            ->assertRedirect(route('tickets.show', $ticket->id));

        $this->assertSame('assigned', $ticket->fresh()->status);
        $this->assertSame('high', $ticket->fresh()->priority);
    }

    public function test_cancelled_ticket_cannot_be_triaged(): void
    {
        $ticket = $this->createTicket(['status' => 'cancelled']);
        $helpdesk = User::factory()->create(['role' => 'helpdesk']);

        $this->actingAs($helpdesk)->put(route('tickets.assign', $ticket->id), [
            'category' => 'Hardware',
            'priority' => 'high',
            'escalated_to_team' => 'None',
        ]);

        $this->assertSame('cancelled', $ticket->fresh()->status);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function staffOnlyActionProvider(): array
    {
        return [
            'update_analysis' => ['update_analysis', ['status' => 'analyzing']],
            'save_notes' => ['save_notes', ['status' => 'in_progress']],
            'update_notes' => ['update_notes', ['status' => 'in_progress']],
            'resolve' => ['resolve', ['status' => 'in_progress']],
            'close' => ['close', ['status' => 'closed']],
            'preventive_action' => ['preventive_action', ['status' => 'closed', 'requires_preventive_measure' => true, 'preventive_measure' => 'in_progress']],
            'close_preventive_measure' => ['close_preventive_measure', ['status' => 'closed', 'requires_preventive_measure' => true, 'preventive_measure' => 'pending_review']],
        ];
    }

    #[DataProvider('staffOnlyActionProvider')]
    public function test_normal_user_cannot_perform_staff_actions(string $action, array $ticketState): void
    {
        $ticket = $this->createTicket($ticketState);
        $before = $ticket->fresh()->only(['status', 'preventive_measure', 'resolution_notes']);

        $response = $this->actingAs($this->owner)
            ->put(route('tickets.updateStatus', $ticket->id), [
                'action' => $action,
                'resolution_notes' => 'แก้ไขโดยผู้ไม่มีสิทธิ์',
                'requires_preventive_measure' => 0,
            ]);

        // ถูกปฏิเสธด้วย 403 หรือโดยตัวกันใบงานที่ปิดแล้ว (redirect พร้อม error) ก็ได้ แต่ต้องไม่สำเร็จ
        $this->assertContains($response->status(), [302, 403]);
        $response->assertSessionMissing('success');
        $this->assertSame($before, $ticket->fresh()->only(['status', 'preventive_measure', 'resolution_notes']));
    }

    public function test_other_user_cannot_accept_resolution_of_someone_elses_ticket(): void
    {
        $ticket = $this->createTicket(['status' => 'resolved', 'resolved_at' => now()]);
        $otherUser = User::factory()->create(['role' => 'user']);

        $this->actingAs($otherUser)
            ->put(route('tickets.updateStatus', $ticket->id), ['action' => 'accept_resolution'])
            ->assertForbidden();

        $this->assertSame('resolved', $ticket->fresh()->status);
    }

    public function test_requester_cannot_accept_resolution_before_ticket_is_resolved(): void
    {
        $ticket = $this->createTicket(['status' => 'pending']);

        $this->actingAs($this->owner)
            ->put(route('tickets.updateStatus', $ticket->id), ['action' => 'accept_resolution', 'rating' => 5]);

        $this->assertSame('pending', $ticket->fresh()->status);
    }

    public function test_requester_can_accept_resolved_ticket(): void
    {
        $ticket = $this->createTicket(['status' => 'resolved', 'resolved_at' => now()]);

        $this->actingAs($this->owner)
            ->put(route('tickets.updateStatus', $ticket->id), ['action' => 'accept_resolution', 'rating' => 5])
            ->assertRedirect(route('tickets.show', $ticket->id));

        $this->assertSame('closed', $ticket->fresh()->status);
    }

    public function test_csat_rating_must_be_between_one_and_five(): void
    {
        foreach ([0, 6, 99, 'abc'] as $invalidRating) {
            $ticket = $this->createTicket(['status' => 'resolved', 'resolved_at' => now()]);

            $this->actingAs($this->owner)
                ->put(route('tickets.updateStatus', $ticket->id), ['action' => 'accept_resolution', 'rating' => $invalidRating])
                ->assertSessionHasErrors('rating');

            $this->assertSame('resolved', $ticket->fresh()->status);
            $this->assertNull($ticket->fresh()->rating);
        }
    }

    public function test_requester_must_give_csat_rating_when_accepting(): void
    {
        $ticket = $this->createTicket(['status' => 'resolved', 'resolved_at' => now()]);

        $this->actingAs($this->owner)
            ->put(route('tickets.updateStatus', $ticket->id), ['action' => 'accept_resolution'])
            ->assertSessionHasErrors('rating');

        $this->assertSame('resolved', $ticket->fresh()->status);
    }

    public function test_helpdesk_can_accept_on_behalf_without_rating_after_five_minutes(): void
    {
        $ticket = $this->createTicket(['status' => 'resolved', 'resolved_at' => now()->subMinutes(6)]);
        $helpdesk = User::factory()->create(['role' => 'helpdesk']);

        $this->actingAs($helpdesk)
            ->put(route('tickets.updateStatus', $ticket->id), ['action' => 'accept_resolution']);

        $this->assertSame('closed', $ticket->fresh()->status);
        $this->assertNull($ticket->fresh()->rating);
    }

    public function test_helpdesk_cannot_resolve_ticket_that_is_not_in_progress(): void
    {
        $ticket = $this->createTicket(['status' => 'pending']);
        $helpdesk = User::factory()->create(['role' => 'helpdesk']);

        $this->actingAs($helpdesk)
            ->put(route('tickets.updateStatus', $ticket->id), ['action' => 'resolve', 'resolution_notes' => 'รีสตาร์ทเครื่อง']);

        $this->assertSame('pending', $ticket->fresh()->status);
    }

    public function test_helpdesk_can_resolve_own_in_progress_ticket(): void
    {
        $ticket = $this->createTicket(['status' => 'in_progress']);
        $helpdesk = User::factory()->create(['role' => 'helpdesk']);

        $this->actingAs($helpdesk)
            ->put(route('tickets.updateStatus', $ticket->id), ['action' => 'resolve', 'resolution_notes' => 'รีสตาร์ทเครื่อง']);

        $this->assertSame('resolved', $ticket->fresh()->status);
    }

    public function test_technician_of_another_team_cannot_resolve_ticket(): void
    {
        $hardwareTeam = Team::firstOrCreate(['code' => 'HW'], ['name' => 'Hardware']);
        $softwareTeam = Team::firstOrCreate(['code' => 'SW'], ['name' => 'Software']);
        $softwareTech = User::factory()->create(['role' => 'technician']);
        $softwareTech->teams()->attach($softwareTeam->id);

        $ticket = $this->createTicket(['status' => 'in_progress', 'escalated_to_team' => $hardwareTeam->name]);

        $this->actingAs($softwareTech)
            ->put(route('tickets.updateStatus', $ticket->id), ['action' => 'resolve', 'resolution_notes' => 'เปลี่ยน RAM'])
            ->assertForbidden();

        $this->assertSame('in_progress', $ticket->fresh()->status);
    }

    public function test_technician_of_assigned_team_can_resolve_ticket(): void
    {
        $hardwareTeam = Team::firstOrCreate(['code' => 'HW'], ['name' => 'Hardware']);
        $hardwareTech = User::factory()->create(['role' => 'technician']);
        $hardwareTech->teams()->attach($hardwareTeam->id);

        $ticket = $this->createTicket(['status' => 'in_progress', 'escalated_to_team' => $hardwareTeam->name]);

        $this->actingAs($hardwareTech)
            ->put(route('tickets.updateStatus', $ticket->id), ['action' => 'resolve', 'resolution_notes' => 'เปลี่ยน RAM']);

        $this->assertSame('resolved', $ticket->fresh()->status);
    }

    public function test_manager_review_is_only_allowed_on_closed_tickets(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $openTicket = $this->createTicket(['status' => 'in_progress']);

        $this->actingAs($manager)
            ->put(route('tickets.updateStatus', $openTicket->id), ['action' => 'close', 'requires_preventive_measure' => 0]);

        $this->assertSame('in_progress', $openTicket->fresh()->status);
        $this->assertNull($openTicket->fresh()->requires_preventive_measure);
    }

    public function test_only_manager_can_close_preventive_measure_in_pending_review(): void
    {
        $helpdesk = User::factory()->create(['role' => 'helpdesk']);
        $manager = User::factory()->create(['role' => 'manager']);
        $ticket = $this->createTicket([
            'status' => 'closed',
            'requires_preventive_measure' => true,
            'preventive_measure' => 'pending_review',
        ]);

        $this->actingAs($helpdesk)
            ->put(route('tickets.updateStatus', $ticket->id), ['action' => 'close_preventive_measure'])
            ->assertForbidden();
        $this->assertSame('pending_review', $ticket->fresh()->preventive_measure);

        $this->actingAs($manager)
            ->put(route('tickets.updateStatus', $ticket->id), ['action' => 'close_preventive_measure']);
        $this->assertSame('done', $ticket->fresh()->preventive_measure);
    }

    public function test_manager_cannot_close_preventive_measure_before_review(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $ticket = $this->createTicket([
            'status' => 'closed',
            'requires_preventive_measure' => true,
            'preventive_measure' => 'in_progress',
        ]);

        $this->actingAs($manager)
            ->put(route('tickets.updateStatus', $ticket->id), ['action' => 'close_preventive_measure']);

        $this->assertSame('in_progress', $ticket->fresh()->preventive_measure);
    }
}
