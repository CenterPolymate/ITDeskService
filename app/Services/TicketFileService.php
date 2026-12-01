<?php

namespace App\Services;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * จัดเก็บและเปิดไฟล์แนบของใบงาน (รูปตอนแจ้งซ่อมและรูปในช่องพูดคุย)
 *
 * ไฟล์ใหม่เก็บบน disk ส่วนตัว (`local` = storage/app/private) ซึ่งเปิดผ่าน URL ตรงไม่ได้
 * ต้องเปิดผ่าน Route ที่ตรวจสิทธิ์เท่านั้น ส่วนไฟล์เก่าที่ยังอยู่บน disk `public`
 * ยังเปิดได้ (Legacy) จนกว่าจะย้ายด้วยคำสั่ง `php artisan attachments:make-private`
 */
class TicketFileService
{
    public const DISK = 'local';

    public const LEGACY_DISK = 'public';

    /**
     * โฟลเดอร์ที่เก็บไฟล์แนบของใบงาน (รูปตอนแจ้งซ่อม และรูปในช่องพูดคุย)
     */
    public const FOLDERS = ['attachments', 'comments'];

    public function store(UploadedFile $file, string $folder): string
    {
        return $file->store($folder, self::DISK);
    }

    /**
     * ส่งไฟล์ให้เบราว์เซอร์แสดงผล (inline) หรือ 404 หากไม่พบไฟล์
     */
    public function response(?string $path): BinaryFileResponse
    {
        $disk = $this->diskContaining($path);
        abort_if($disk === null, 404, 'ไม่พบไฟล์แนบ');

        return response()->file($disk->path($path), [
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function delete(?string $path): void
    {
        if (! $path) {
            return;
        }

        foreach ([self::DISK, self::LEGACY_DISK] as $diskName) {
            Storage::disk($diskName)->delete($path);
        }
    }

    /**
     * ย้ายไฟล์จาก disk public ไป disk ส่วนตัว (ไม่เปลี่ยน path ในฐานข้อมูล)
     *
     * @return 'moved'|'already_private'|'missing'
     */
    public function moveToPrivate(string $path, bool $dryRun = false): string
    {
        $private = Storage::disk(self::DISK);
        $public = Storage::disk(self::LEGACY_DISK);

        if ($private->exists($path)) {
            if (! $dryRun && $public->exists($path)) {
                $public->delete($path);
            }

            return 'already_private';
        }

        if (! $public->exists($path)) {
            return 'missing';
        }

        if (! $dryRun) {
            $private->writeStream($path, $public->readStream($path));
            if ($private->size($path) !== $public->size($path)) {
                $private->delete($path);
                throw new \RuntimeException("คัดลอกไฟล์ไม่สมบูรณ์: {$path}");
            }
            $public->delete($path);
        }

        return 'moved';
    }

    private function diskContaining(?string $path): ?Filesystem
    {
        if (! $path || str_contains($path, '..')) {
            return null;
        }

        foreach ([self::DISK, self::LEGACY_DISK] as $diskName) {
            $disk = Storage::disk($diskName);
            if ($disk->exists($path)) {
                return $disk;
            }
        }

        return null;
    }
}
