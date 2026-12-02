<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SystemStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class SystemStatusTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, string> label => status ของแถวในหมวดที่ระบุ
     */
    private function rowStatuses(string $sectionKey): array
    {
        $report = app(SystemStatusService::class)->report();
        $section = collect($report['sections'])->firstWhere('key', $sectionKey);

        return collect($section['rows'])->pluck('status', 'label')->all();
    }

    public function test_only_administrator_can_view_system_status(): void
    {
        foreach (['manager', 'helpdesk', 'technician', 'user'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))
                ->get(route('system_status.index'))
                ->assertForbidden();
        }

        $this->actingAs(User::factory()->create(['role' => 'administrator']))
            ->get(route('system_status.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('SystemStatus/Index')
                ->has('report.sections', 6)
                ->has('report.checked_at')
                ->has('report.overall')
            );
    }

    public function test_debug_mode_and_wrong_timezone_are_reported_as_errors(): void
    {
        config(['app.debug' => true, 'app.timezone' => 'UTC']);

        $report = app(SystemStatusService::class)->report();

        $this->assertSame('error', $report['overall']);
        $issueLabels = array_column($report['issues'], 'label');
        $this->assertContains('โหมดแสดงรายละเอียด error (APP_DEBUG)', $issueLabels);
        $this->assertContains('เขตเวลาของแอป', $issueLabels);
    }

    public function test_production_security_settings_pass(): void
    {
        config([
            'app.debug' => false,
            'app.url' => 'https://itdesk.example.com',
            'session.secure' => true,
            'backup.backup.password' => 'secret',
        ]);

        $this->assertSame([
            'โหมดแสดงรายละเอียด error (APP_DEBUG)' => 'ok',
            'ที่อยู่เว็บ (APP_URL)' => 'ok',
            'cookie ส่งเฉพาะ https (SESSION_SECURE_COOKIE)' => 'ok',
            'เข้ารหัสไฟล์ Backup (BACKUP_ARCHIVE_PASSWORD)' => 'ok',
        ], $this->rowStatuses('security'));
    }

    public function test_scheduler_heartbeat_status(): void
    {
        Cache::forget('scheduler_last_heartbeat');
        $this->assertSame('error', $this->rowStatuses('background')['Cron Scheduler']);

        Cache::put('scheduler_last_heartbeat', now()->toIso8601String());
        $this->assertSame('ok', $this->rowStatuses('background')['Cron Scheduler']);

        Cache::put('scheduler_last_heartbeat', now()->subMinutes(10)->toIso8601String());
        $this->assertSame('error', $this->rowStatuses('background')['Cron Scheduler']);
    }

    public function test_stuck_queue_jobs_are_reported(): void
    {
        config(['queue.default' => 'database']);

        $this->assertSame('ok', $this->rowStatuses('background')['งานค้างในคิว']);

        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => '{}',
            'attempts' => 0,
            'available_at' => now()->subMinutes(30)->timestamp,
            'created_at' => now()->subMinutes(30)->timestamp,
        ]);

        $this->assertSame('error', $this->rowStatuses('background')['งานค้างในคิว']);
    }

    public function test_missing_backup_is_reported_and_recent_backup_passes(): void
    {
        Storage::fake('local');
        config(['backup.backup.destination.disks' => ['local'], 'backup.backup.name' => 'ITDeskService']);

        $this->assertSame('error', $this->rowStatuses('backup')['backup ล่าสุด']);

        Storage::disk('local')->put('ITDeskService/DB_2026-12-01-00-00-00.zip', str_repeat('x', 4096));

        $statuses = $this->rowStatuses('backup');
        $this->assertSame('ok', $statuses['backup ล่าสุด']);
        $this->assertSame('ok', $statuses['ขนาดไฟล์ล่าสุด']);
    }

    public function test_system_status_page_does_not_modify_data(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $userCount = User::count();

        $this->actingAs($admin)->get(route('system_status.index'))->assertOk();

        $this->assertSame($userCount, User::count());
        $this->assertDatabaseCount('audit_logs', 0);
    }
}
