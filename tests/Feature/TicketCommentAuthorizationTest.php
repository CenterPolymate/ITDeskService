<?php

namespace Tests\Feature;

use App\Models\HelpdeskCase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ผู้ใช้ทั่วไปส่งข้อความได้เฉพาะใบงานของตนเอง (Go-Live Audit H3)
 */
class TicketCommentAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['role' => 'user', 'email' => 'owner@example.com']);
    }

    private function createTicket(string $status = 'pending'): HelpdeskCase
    {
        return HelpdeskCase::create([
            'ticket_no' => 'IT-202612-0001',
            'title' => 'อินเทอร์เน็ตใช้งานไม่ได้',
            'description' => 'เชื่อมต่อ Wi-Fi ไม่ได้',
            'category' => 'Other',
            'priority' => 'medium',
            'status' => $status,
            'user_id' => $this->owner->id,
            'requester_name' => $this->owner->name,
            'requester_email' => $this->owner->email,
            'requester_phone' => '0811111111',
            'location' => 'อาคาร A ชั้น 2',
        ]);
    }

    public function test_user_cannot_comment_on_someone_elses_ticket(): void
    {
        $ticket = $this->createTicket();
        $otherUser = User::factory()->create(['role' => 'user']);

        $this->actingAs($otherUser)
            ->post(route('tickets.comments.store', $ticket->id), ['message' => 'สวัสดี'])
            ->assertForbidden();

        $this->assertSame(0, $ticket->comments()->count());
    }

    public function test_requester_can_comment_on_own_ticket(): void
    {
        $ticket = $this->createTicket();

        $this->actingAs($this->owner)
            ->post(route('tickets.comments.store', $ticket->id), ['message' => 'ช่างสะดวกเข้ามาช่วงบ่ายไหมครับ'])
            ->assertRedirect();

        $this->assertSame(1, $ticket->comments()->count());
    }

    public function test_comment_longer_than_5000_characters_is_rejected_with_thai_message(): void
    {
        $ticket = $this->createTicket();

        $this->actingAs($this->owner)
            ->post(route('tickets.comments.store', $ticket->id), ['message' => str_repeat('ก', 5001)])
            ->assertSessionHasErrors(['message' => 'ข้อความต้องไม่เกิน 5,000 ตัวอักษร']);

        $this->assertSame(0, $ticket->comments()->count());
    }

    public function test_it_staff_can_comment_on_any_open_ticket(): void
    {
        $ticket = $this->createTicket('assigned');
        $helpdesk = User::factory()->create(['role' => 'helpdesk']);

        $this->actingAs($helpdesk)
            ->post(route('tickets.comments.store', $ticket->id), ['message' => 'รับเรื่องแล้วครับ'])
            ->assertRedirect();

        $this->assertSame(1, $ticket->comments()->count());
    }

    public function test_cannot_comment_on_closed_or_cancelled_ticket(): void
    {
        foreach (['closed', 'cancelled'] as $status) {
            HelpdeskCase::query()->delete();
            $ticket = $this->createTicket($status);

            $this->actingAs($this->owner)
                ->post(route('tickets.comments.store', $ticket->id), ['message' => 'ข้อความหลังปิดงาน'])
                ->assertSessionHas('error');

            $this->assertSame(0, $ticket->comments()->count());
        }
    }
}
