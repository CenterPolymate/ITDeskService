<?php

namespace Tests\Feature;

use App\Models\HelpdeskCase;
use App\Services\TicketNumberService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * เลขที่ใบงาน/PCAR ต้องเป็น Running Number รายเดือนและไม่ชนกันเมื่อเปิดเคสพร้อมกัน (Go-Live Audit M5, M6)
 */
class TicketNumberServiceTest extends TestCase
{
    use RefreshDatabase;

    private TicketNumberService $numbers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->numbers = app(TicketNumberService::class);
        $this->travelTo(now()->setDate(2026, 12, 15));
    }

    protected function tearDown(): void
    {
        HelpdeskCase::flushEventListeners();

        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function ticketAttributes(): array
    {
        return [
            'title' => 'คอมพิวเตอร์เปิดไม่ติด',
            'description' => 'กดปุ่ม Power แล้วไม่มีไฟ',
            'category' => 'Other',
            'priority' => 'medium',
            'status' => 'pending',
            'requester_name' => 'ผู้แจ้ง',
            'requester_email' => 'owner@example.com',
            'requester_phone' => '0811111111',
            'location' => 'อาคาร A',
        ];
    }

    public function test_ticket_numbers_run_sequentially_within_month(): void
    {
        $first = $this->numbers->createTicket($this->ticketAttributes());
        $second = $this->numbers->createTicket($this->ticketAttributes());

        $this->assertSame('IT-202612-0001', $first->ticket_no);
        $this->assertSame('IT-202612-0002', $second->ticket_no);
    }

    public function test_ticket_numbers_restart_each_month(): void
    {
        $this->numbers->createTicket($this->ticketAttributes());

        $this->travelTo(now()->setDate(2027, 1, 2));

        $this->assertSame('IT-202701-0001', $this->numbers->createTicket($this->ticketAttributes())->ticket_no);
    }

    public function test_retries_with_next_number_when_a_concurrent_request_takes_the_same_number(): void
    {
        $injected = false;

        // จำลองอีกคำขอหนึ่งที่บันทึกเลขเดียวกันลงไปก่อนพอดี (Race Condition)
        HelpdeskCase::creating(function (HelpdeskCase $ticket) use (&$injected): void {
            if ($injected) {
                return;
            }

            $injected = true;
            DB::table('helpdesk_cases')->insert([
                ...$this->ticketAttributes(),
                'ticket_no' => $ticket->ticket_no,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $ticket = $this->numbers->createTicket($this->ticketAttributes());

        $this->assertSame('IT-202612-0002', $ticket->ticket_no);
        $this->assertSame(2, HelpdeskCase::count());
    }

    public function test_pcar_number_is_issued_once_and_reused_on_reactivation(): void
    {
        $ticket = $this->numbers->createTicket($this->ticketAttributes());

        $this->numbers->assignPcarNumber($ticket, ['preventive_measure' => 'in_progress']);
        $this->assertSame('PCAR-202612-0001', $ticket->fresh()->pcar_no);

        $this->travelTo(now()->setDate(2027, 2, 1));
        $this->numbers->assignPcarNumber($ticket->fresh(), ['preventive_measure' => 'in_progress']);

        $this->assertSame('PCAR-202612-0001', $ticket->fresh()->pcar_no);
    }

    public function test_pcar_numbers_run_sequentially(): void
    {
        $first = $this->numbers->createTicket($this->ticketAttributes());
        $second = $this->numbers->createTicket($this->ticketAttributes());

        $this->numbers->assignPcarNumber($first);
        $this->numbers->assignPcarNumber($second);

        $this->assertSame('PCAR-202612-0001', $first->fresh()->pcar_no);
        $this->assertSame('PCAR-202612-0002', $second->fresh()->pcar_no);
    }
}
