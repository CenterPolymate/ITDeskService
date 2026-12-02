<?php

namespace Tests\Feature;

use App\Models\HelpdeskCase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * หน้าพิมพ์ P-CAR และหน้า LIFF ต้องใช้ CSS ที่ build ในเครื่อง ไม่พึ่ง cdn.tailwindcss.com
 * เพื่อให้ใช้งานได้บนเครือข่ายภายในที่ไม่มีอินเทอร์เน็ต (Go-Live Audit M3)
 */
class StandalonePageAssetsTest extends TestCase
{
    use RefreshDatabase;

    public function test_pcar_print_page_uses_local_tailwind_build(): void
    {
        $owner = User::factory()->create(['role' => 'user', 'email' => 'owner@example.com']);
        $ticket = HelpdeskCase::create([
            'ticket_no' => 'IT-202612-0001',
            'title' => 'คอมพิวเตอร์เปิดไม่ติด',
            'description' => 'กดปุ่ม Power แล้วไม่มีไฟ',
            'category' => 'Hardware',
            'priority' => 'medium',
            'status' => 'closed',
            'user_id' => $owner->id,
            'requester_name' => $owner->name,
            'requester_email' => $owner->email,
            'requester_phone' => '0811111111',
            'location' => 'อาคาร A',
        ]);

        $html = $this->actingAs($owner)->get(route('tickets.print', $ticket->id))->assertOk()->getContent();

        $this->assertStringNotContainsString('cdn.tailwindcss.com', $html);
        $this->assertStringContainsString('/build/assets/standalone-', $html);
        // CSS ต้องโหลดหลัง <style> ของหน้า เพื่อคงลำดับ Cascade เดิม (Pixel-perfect)
        $this->assertGreaterThan(strpos($html, '</style>'), strpos($html, '/build/assets/standalone-'));
    }

    public function test_liff_link_page_uses_local_tailwind_build(): void
    {
        $html = $this->get('/line/link-account')->assertOk()->getContent();

        $this->assertStringNotContainsString('cdn.tailwindcss.com', $html);
        $this->assertStringContainsString('/build/assets/standalone-', $html);
    }
}
