<?php

namespace App\Console\Commands;

use App\Models\Attachment;
use App\Models\HelpdeskCase;
use App\Models\TicketComment;
use App\Services\TicketFileService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * ย้ายไฟล์แนบของใบงานที่อัปโหลดไว้ก่อนหน้า จาก storage/app/public (เปิดผ่าน URL ได้โดยไม่ต้องล็อกอิน)
 * ไปยัง storage/app/private (เปิดได้เฉพาะผ่าน Route ที่ตรวจสิทธิ์) โดยไม่แก้ path ในฐานข้อมูล
 * รันซ้ำได้อย่างปลอดภัย (ไฟล์ที่ย้ายแล้วจะถูกข้าม)
 */
class MakeAttachmentsPrivate extends Command
{
    protected $signature = 'attachments:make-private {--dry-run : แสดงผลว่าจะย้ายไฟล์ใดบ้าง โดยยังไม่ย้ายจริง}';

    protected $description = 'ย้ายไฟล์แนบของใบงานจาก disk public ไปยัง disk ส่วนตัว (private)';

    public function handle(TicketFileService $files): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $paths = Attachment::where('attachable_type', HelpdeskCase::class)->pluck('file_path')
            ->merge(TicketComment::whereNotNull('attachment_path')->pluck('attachment_path'))
            ->merge(HelpdeskCase::whereNotNull('attachment_path')->pluck('attachment_path'))
            ->filter()
            ->unique()
            ->values();

        $summary = ['moved' => 0, 'already_private' => 0, 'missing' => 0];

        foreach ($paths as $path) {
            $result = $files->moveToPrivate($path, $dryRun);
            $summary[$result]++;

            if ($result === 'missing') {
                $this->warn("ไม่พบไฟล์: {$path}");
            }
        }

        // ไฟล์ที่ค้างในโฟลเดอร์ไฟล์แนบแต่ไม่ผูกกับใบงานใด (เช่น จากเคสที่ถูกลบ) ยังเปิดได้แบบสาธารณะ
        // จึงย้ายไปเก็บแบบส่วนตัวด้วย (ย้ายเท่านั้น ไม่ลบ)
        $orphans = collect(TicketFileService::FOLDERS)
            ->flatMap(fn (string $folder): array => Storage::disk(TicketFileService::LEGACY_DISK)->allFiles($folder))
            ->diff($paths)
            ->values();

        foreach ($orphans as $path) {
            $files->moveToPrivate($path, $dryRun);
        }

        $this->table(
            ['ผลลัพธ์', 'จำนวนไฟล์'],
            [
                [$dryRun ? 'จะย้ายไป private' : 'ย้ายไป private แล้ว', $summary['moved']],
                ['อยู่ใน private อยู่แล้ว', $summary['already_private']],
                ['ไม่พบไฟล์', $summary['missing']],
                [$dryRun ? 'ไฟล์ไม่มีเจ้าของ (จะย้ายไป private)' : 'ไฟล์ไม่มีเจ้าของ (ย้ายไป private แล้ว)', $orphans->count()],
            ]
        );

        if ($dryRun) {
            $this->info('โหมดทดลอง (--dry-run): ยังไม่มีการย้ายไฟล์จริง');
        }

        return self::SUCCESS;
    }
}
