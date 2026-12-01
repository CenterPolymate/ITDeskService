<?php

namespace Tests\Feature;

use App\Models\HelpdeskCase;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * หน้ารายละเอียดใบงานต้องไม่ส่งข้อมูลส่วนตัวของเจ้าหน้าที่ไปใน props (Go-Live Audit M2)
 */
class TicketShowPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $technician;

    private HelpdeskCase $ticket;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['role' => 'user', 'name' => 'สมชาย ผู้แจ้ง', 'email' => 'owner@example.com']);
        $this->technician = User::factory()->create([
            'role' => 'technician',
            'name' => 'ช่างวิชัย ตัวจริง',
            'email' => 'wichai@example.com',
            'phone' => '0899999999',
            'line_user_id' => 'U-secret-line-id',
        ]);
        $team = Team::firstOrCreate(['code' => 'HW'], ['name' => 'Hardware']);
        $this->technician->teams()->attach($team->id);

        $this->ticket = HelpdeskCase::create([
            'ticket_no' => 'IT-202612-0001',
            'title' => 'คอมพิวเตอร์เปิดไม่ติด',
            'description' => 'กดปุ่ม Power แล้วไม่มีไฟ',
            'category' => 'Hardware',
            'priority' => 'medium',
            'status' => 'resolved',
            'escalated_to_team' => $team->name,
            'user_id' => $this->owner->id,
            'requester_name' => $this->owner->name,
            'requester_email' => $this->owner->email,
            'requester_phone' => '0811111111',
            'location' => 'อาคาร A',
            'analyzing_by' => $this->technician->id,
            'resolved_by' => $this->technician->id,
            'resolved_at' => now(),
        ]);

        $this->ticket->comments()->create(['user_id' => $this->technician->id, 'message' => 'กำลังเข้าไปตรวจสอบครับ']);
        $this->ticket->comments()->create(['user_id' => $this->owner->id, 'message' => 'ขอบคุณครับ']);
    }

    public function test_requester_does_not_receive_staff_identity_in_props(): void
    {
        $response = $this->actingAs($this->owner)->get(route('tickets.show', $this->ticket->id));

        $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Tickets/Show')
            ->where('ticket.resolved_by.name', 'ทีมงานไอที')
            ->where('ticket.analyzing_by.name', 'ทีมงานไอที')
            ->missing('ticket.resolved_by.email')
            ->missing('ticket.resolved_by.teams')
            ->where('ticket.comments.0.user.name', 'ทีมงานไอที')
            ->where('ticket.comments.1.user.name', 'สมชาย ผู้แจ้ง')
        );

        $html = $response->getContent();
        foreach (['ช่างวิชัย ตัวจริง', 'wichai@example.com', '0899999999', 'U-secret-line-id'] as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }
    }

    public function test_it_staff_see_real_names_but_no_contact_details(): void
    {
        $helpdesk = User::factory()->create(['role' => 'helpdesk']);

        $response = $this->actingAs($helpdesk)->get(route('tickets.show', $this->ticket->id));

        $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('ticket.resolved_by.name', 'ช่างวิชัย ตัวจริง')
            ->where('ticket.resolved_by.role', 'technician')
            ->where('ticket.resolved_by.teams.0.code', 'HW')
            ->missing('ticket.resolved_by.email')
            ->missing('ticket.resolved_by.phone')
            ->missing('ticket.resolved_by.line_user_id')
            ->missing('ticket.resolved_by.last_login_at')
            ->where('ticket.comments.0.user.name', 'ช่างวิชัย ตัวจริง')
        );

        $html = $response->getContent();
        foreach (['wichai@example.com', '0899999999', 'U-secret-line-id'] as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }
    }
}
