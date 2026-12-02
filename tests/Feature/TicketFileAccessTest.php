<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\HelpdeskCase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * ไฟล์แนบของใบงานต้องเปิดได้เฉพาะผู้ที่มีสิทธิ์ดูใบงาน (Go-Live Audit M4)
 */
class TicketFileAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');

        $this->owner = User::factory()->create(['role' => 'user', 'email' => 'owner@example.com']);
    }

    private function createTicketWithUpload(): HelpdeskCase
    {
        $this->actingAs($this->owner)->post(route('tickets.store'), [
            'title' => 'จอภาพไม่ติด',
            'description' => 'เปิดเครื่องแล้วจอดำ',
            'location' => 'อาคาร A ชั้น 2',
            'requester_phone' => '0811111111',
            'is_machine_stopped' => 0,
            'attachments' => [UploadedFile::fake()->image('screen.jpg', 50, 50)],
        ])->assertRedirect(route('dashboard'));

        return HelpdeskCase::latest('id')->firstOrFail();
    }

    public function test_new_ticket_attachment_is_stored_privately(): void
    {
        $ticket = $this->createTicketWithUpload();
        $attachment = $ticket->attachments()->firstOrFail();

        Storage::disk('local')->assertExists($attachment->file_path);
        Storage::disk('public')->assertMissing($attachment->file_path);
    }

    public function test_only_users_who_can_view_the_ticket_can_open_its_attachment(): void
    {
        $attachment = $this->createTicketWithUpload()->attachments()->firstOrFail();
        $url = route('files.attachment', $attachment->id);

        $this->actingAs($this->owner)->get($url)->assertOk();
        $this->actingAs(User::factory()->create(['role' => 'helpdesk']))->get($url)->assertOk();
        $this->actingAs(User::factory()->create(['role' => 'user']))->get($url)->assertForbidden();

        auth()->logout();
        $this->get($url)->assertRedirect(route('login'));
    }

    public function test_comment_attachment_is_private_and_access_controlled(): void
    {
        $ticket = $this->createTicketWithUpload();

        $this->actingAs($this->owner)->post(route('tickets.comments.store', $ticket->id), [
            'attachment' => UploadedFile::fake()->image('photo.png', 40, 40),
        ])->assertRedirect();

        $comment = $ticket->comments()->firstOrFail();
        Storage::disk('local')->assertExists($comment->attachment_path);
        Storage::disk('public')->assertMissing($comment->attachment_path);

        $url = route('files.comment', $comment->id);
        $this->assertSame($url, $comment->attachment_url);
        $this->actingAs($this->owner)->get($url)->assertOk();
        $this->actingAs(User::factory()->create(['role' => 'user']))->get($url)->assertForbidden();
    }

    public function test_legacy_public_files_are_still_served_through_the_protected_route(): void
    {
        $ticket = $this->createTicketWithUpload();
        Storage::disk('public')->put('attachments/legacy.jpg', 'legacy-image');
        $legacy = $ticket->attachments()->create([
            'file_path' => 'attachments/legacy.jpg',
            'file_name' => 'legacy.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 12,
        ]);

        $this->actingAs($this->owner)->get(route('files.attachment', $legacy->id))->assertOk();
    }

    public function test_missing_file_returns_404(): void
    {
        $ticket = $this->createTicketWithUpload();
        $missing = $ticket->attachments()->create([
            'file_path' => 'attachments/does-not-exist.jpg',
            'file_name' => 'x.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 1,
        ]);

        $this->actingAs($this->owner)->get(route('files.attachment', $missing->id))->assertNotFound();
    }

    public function test_ticket_page_exposes_protected_urls_not_storage_paths(): void
    {
        $ticket = $this->createTicketWithUpload();
        $attachment = $ticket->attachments()->firstOrFail();

        $this->actingAs($this->owner)->get(route('tickets.show', $ticket->id))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('ticket.attachments.0.url', route('files.attachment', $attachment->id))
                ->missing('ticket.attachments.0.file_path')
            );
    }

    public function test_make_private_command_moves_existing_public_files(): void
    {
        $ticket = $this->createTicketWithUpload();
        Storage::disk('public')->put('attachments/old.jpg', 'old-image');
        $ticket->attachments()->create([
            'file_path' => 'attachments/old.jpg',
            'file_name' => 'old.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 9,
        ]);

        $this->artisan('attachments:make-private', ['--dry-run' => true])->assertSuccessful();
        Storage::disk('public')->assertExists('attachments/old.jpg');

        $this->artisan('attachments:make-private')->assertSuccessful();
        Storage::disk('public')->assertMissing('attachments/old.jpg');
        Storage::disk('local')->assertExists('attachments/old.jpg');
        $this->assertSame('old-image', Storage::disk('local')->get('attachments/old.jpg'));

        // รันซ้ำได้อย่างปลอดภัย
        $this->artisan('attachments:make-private')->assertSuccessful();
        Storage::disk('local')->assertExists('attachments/old.jpg');
        $this->assertSame(2, Attachment::count());
    }

    public function test_make_private_command_also_moves_orphan_files_without_deleting_them(): void
    {
        Storage::disk('public')->put('attachments/orphan.jpg', 'orphan-image');
        Storage::disk('public')->put('comments/orphan.png', 'orphan-comment');
        Storage::disk('public')->put('branding/logo.png', 'logo');

        $this->artisan('attachments:make-private')->assertSuccessful();

        Storage::disk('public')->assertMissing(['attachments/orphan.jpg', 'comments/orphan.png']);
        $this->assertSame('orphan-image', Storage::disk('local')->get('attachments/orphan.jpg'));
        $this->assertSame('orphan-comment', Storage::disk('local')->get('comments/orphan.png'));
        // โลโก้ของระบบต้องยังเป็นสาธารณะ (หน้า Login ต้องใช้)
        Storage::disk('public')->assertExists('branding/logo.png');
    }
}
