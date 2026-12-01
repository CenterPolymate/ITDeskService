<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * ตรวจสถานะความพร้อมของระบบแบบอ่านอย่างเดียว (Read-only) สำหรับหน้า System Status
 * ทุกการตรวจต้องไม่แก้ไขข้อมูล ไฟล์ หรือการตั้งค่าใด ๆ
 */
class SystemStatusService
{
    public const OK = 'ok';

    public const WARNING = 'warning';

    public const ERROR = 'error';

    public const INFO = 'info';

    private const TIMEZONE = 'Asia/Bangkok';

    /**
     * @return array{checked_at: string, overall: string, issues: array<int, array<string, string>>, sections: array<int, array<string, mixed>>}
     */
    public function report(): array
    {
        $sections = [
            $this->section('application', 'โปรแกรม', $this->applicationRows()),
            $this->section('security', 'ค่าความปลอดภัย', $this->securityRows()),
            $this->section('database', 'ฐานข้อมูล', $this->databaseRows()),
            $this->section('backup', 'Backup ฐานข้อมูลและไฟล์แนบ', $this->backupRows()),
            $this->section('background', 'งานอัตโนมัติ (Scheduler & Queue)', $this->backgroundRows()),
            $this->section('storage', 'พื้นที่และไฟล์', $this->storageRows()),
        ];

        $issues = [];
        foreach ($sections as $section) {
            foreach ($section['rows'] as $row) {
                if (in_array($row['status'], [self::WARNING, self::ERROR], true)) {
                    $issues[] = [
                        'section' => $section['title'],
                        'label' => $row['label'],
                        'value' => $row['value'],
                        'hint' => $row['hint'],
                        'status' => $row['status'],
                    ];
                }
            }
        }

        usort($issues, fn (array $a, array $b): int => $this->severity($b['status']) <=> $this->severity($a['status']));

        return [
            'checked_at' => now()->timezone(self::TIMEZONE)->locale('th')->translatedFormat('d F Y H:i:s'),
            'overall' => $this->worst(array_column($sections, 'status')),
            'issues' => $issues,
            'sections' => $sections,
        ];
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function applicationRows(): array
    {
        $git = $this->gitRevision();
        $environment = (string) config('app.env');
        $timezone = (string) config('app.timezone');

        return [
            $git
                ? $this->row('โค้ดรุ่น (commit)', $git['commit'].($git['branch'] ? " ({$git['branch']})" : ''), self::OK, 'เลข commit ที่ deploy อยู่ตอนนี้')
                : $this->row('โค้ดรุ่น (commit)', 'อ่านไม่ได้', self::WARNING, 'ไม่พบโฟลเดอร์ .git จึงตรวจไม่ได้ว่า deploy รุ่นไหน'),
            $this->row('Laravel', app()->version(), self::OK),
            $this->row(
                'PHP',
                PHP_VERSION,
                version_compare(PHP_VERSION, '8.3.0', '>=') ? self::OK : self::ERROR,
                version_compare(PHP_VERSION, '8.3.0', '>=') ? '' : 'โปรเจกต์ต้องการ PHP 8.3 ขึ้นไป'
            ),
            $this->row(
                'สภาพแวดล้อม (APP_ENV)',
                $environment,
                $environment === 'production' ? self::OK : self::WARNING,
                $environment === 'production' ? '' : 'เซิร์ฟเวอร์ใช้งานจริงควรตั้ง APP_ENV=production'
            ),
            $this->row(
                'เขตเวลาของแอป',
                $timezone,
                $timezone === self::TIMEZONE ? self::OK : self::ERROR,
                $timezone === self::TIMEZONE ? 'วันเวลาทั้งระบบคำนวณตามเวลาไทย' : 'ระบบต้องใช้ Asia/Bangkok มิฉะนั้น SLA และรายงานจะคลาดเคลื่อน'
            ),
        ];
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function securityRows(): array
    {
        $debug = (bool) config('app.debug');
        $isHttps = str_starts_with(strtolower((string) config('app.url')), 'https://');
        $secureCookie = (bool) config('session.secure');
        $backupPassword = (string) config('backup.backup.password');

        return [
            $this->row(
                'โหมดแสดงรายละเอียด error (APP_DEBUG)',
                $debug ? 'เปิด' : 'ปิด',
                $debug ? self::ERROR : self::OK,
                $debug ? 'ผู้ใช้จะเห็นโค้ดและ path ของเซิร์ฟเวอร์เมื่อเกิด error ต้องตั้ง APP_DEBUG=false' : ''
            ),
            $this->row(
                'ที่อยู่เว็บ (APP_URL)',
                $isHttps ? 'https' : 'http',
                $isHttps ? self::OK : self::WARNING,
                $isHttps ? '' : 'ข้อมูลล็อกอินถูกส่งแบบไม่เข้ารหัส ควรใช้ https'
            ),
            $this->row(
                'cookie ส่งเฉพาะ https (SESSION_SECURE_COOKIE)',
                $secureCookie ? 'เปิด' : 'ปิด',
                $secureCookie ? self::OK : ($isHttps ? self::WARNING : self::INFO),
                $secureCookie ? '' : ($isHttps ? 'เว็บใช้ https แล้ว ควรตั้ง SESSION_SECURE_COOKIE=true' : 'เปิดได้เมื่อเว็บใช้ https แล้วเท่านั้น')
            ),
            $this->row(
                'เข้ารหัสไฟล์ Backup (BACKUP_ARCHIVE_PASSWORD)',
                $backupPassword !== '' ? 'ตั้งแล้ว' : 'ยังไม่ตั้ง',
                $backupPassword !== '' ? self::OK : self::WARNING,
                $backupPassword !== '' ? '' : 'ไฟล์ Backup มีข้อมูลผู้ใช้ทั้งหมด ควรตั้งรหัสเข้ารหัส'
            ),
        ];
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function databaseRows(): array
    {
        try {
            $pdo = DB::connection()->getPdo();
        } catch (\Throwable $e) {
            return [$this->row('เชื่อมต่อฐานข้อมูล', 'เชื่อมต่อไม่ได้', self::ERROR, 'ตรวจค่า DB_* ใน .env และสถานะ MySQL')];
        }

        $driver = DB::connection()->getDriverName();
        $rawVersion = (string) $pdo->getAttribute(\PDO::ATTR_SERVER_VERSION);
        $engine = match ($driver) {
            'mysql', 'mariadb' => stripos($rawVersion, 'mariadb') !== false ? 'MariaDB' : 'MySQL',
            'sqlite' => 'SQLite',
            default => strtoupper($driver),
        };

        $rows = [
            $this->row('เชื่อมต่อฐานข้อมูล', trim($engine.' '.$rawVersion), self::OK),
        ];

        $size = $this->databaseSize($driver);
        $rows[] = $this->row('ขนาดฐานข้อมูล', $size !== null ? $this->humanSize($size) : 'ตรวจไม่ได้', $size !== null ? self::OK : self::INFO);

        if (Schema::hasTable('audit_logs')) {
            $retentionYears = (int) (Setting::where('key', 'audit_log_retention_years')->value('value') ?? 1);
            $retention = $retentionYears >= 99 ? 'เก็บตลอด' : "เก็บ {$retentionYears} ปี";
            $rows[] = $this->row('Audit Log', number_format(AuditLog::count()).' แถว · '.$retention, self::OK);
        }

        $pending = $this->pendingMigrations();
        $rows[] = $pending === null
            ? $this->row('migration ที่ยังไม่ได้รัน', 'ตรวจไม่ได้', self::WARNING, 'ไม่พบตาราง migrations')
            : $this->row(
                'migration ที่ยังไม่ได้รัน',
                $pending === 0 ? 'ไม่มี' : "{$pending} รายการ",
                $pending === 0 ? self::OK : self::WARNING,
                $pending === 0 ? '' : 'รัน php artisan migrate --force หลัง deploy'
            );

        return $rows;
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function backupRows(): array
    {
        $diskName = (string) (config('backup.backup.destination.disks')[0] ?? 'local');
        $backupName = (string) config('backup.backup.name');

        try {
            $disk = Storage::disk($diskName);
            $files = collect($disk->files($backupName))
                ->filter(fn (string $file): bool => str_ends_with($file, '.zip'))
                ->map(fn (string $file): array => [
                    'path' => $file,
                    'name' => basename($file),
                    'size' => $disk->size($file),
                    'modified' => $disk->lastModified($file),
                ])
                ->sortByDesc('modified')
                ->values();
        } catch (\Throwable $e) {
            return [$this->row('backup ล่าสุด', 'อ่านโฟลเดอร์ Backup ไม่ได้', self::ERROR)];
        }

        $isLocalDisk = config("filesystems.disks.{$diskName}.driver") === 'local';
        $locationHint = $isLocalDisk ? 'เก็บอยู่บน server เครื่องเดียวกัน ควรคัดลอกไปเก็บนอกเครื่องเป็นระยะ' : 'เก็บบน disk '.$diskName;

        if ($files->isEmpty()) {
            return [
                $this->row('backup ล่าสุด', 'ไม่พบไฟล์ Backup', self::ERROR, 'ตรวจว่า Cron เรียก schedule:run ได้ หรือกดสำรองข้อมูลที่หน้า Backup'),
                $this->row('จำนวนไฟล์ที่เก็บไว้', '0 ไฟล์', self::ERROR, $locationHint),
            ];
        }

        $latest = $files->first();
        $latestAt = Carbon::createFromTimestamp($latest['modified'])->timezone(self::TIMEZONE);
        $hoursOld = $latestAt->diffInHours(now());
        $ageStatus = $hoursOld <= 26 ? self::OK : ($hoursOld <= 48 ? self::WARNING : self::ERROR);

        $rows = [
            $this->row(
                'backup ล่าสุด',
                $latest['name'],
                $ageStatus,
                $latestAt->locale('th')->diffForHumans().' ('.$latestAt->locale('th')->translatedFormat('d F Y H:i').' น.)'
                    .($ageStatus === self::OK ? '' : ' ระบบควรสำรองทุกวันเวลา 00:00 น.')
            ),
            $this->latestBackupIntegrityRow($disk, $latest['path'], $isLocalDisk),
            $this->row(
                'ขนาดไฟล์ล่าสุด',
                $this->humanSize($latest['size']),
                $latest['size'] > 1024 ? self::OK : self::ERROR,
                $latest['size'] > 1024 ? '' : 'ไฟล์เล็กผิดปกติ อาจสำรองไม่สำเร็จ'
            ),
            $this->row('จำนวนไฟล์ที่เก็บไว้', $files->count().' ไฟล์', $isLocalDisk ? self::WARNING : self::OK, $locationHint),
        ];

        $lastLogLine = $this->lastLine(storage_path('logs/backup.log'));
        if ($lastLogLine !== null) {
            $rows[] = $this->row('บรรทัดล่าสุดใน backup.log', mb_strimwidth($lastLogLine, 0, 160, '…'), self::INFO);
        }

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    private function latestBackupIntegrityRow(mixed $disk, string $path, bool $isLocalDisk): array
    {
        if (! $isLocalDisk || ! class_exists(\ZipArchive::class)) {
            return $this->row('ไฟล์ล่าสุดสมบูรณ์', 'ตรวจไม่ได้', self::INFO, 'ต้องใช้ PHP zip extension และ disk แบบ local');
        }

        $zip = new \ZipArchive;
        $opened = $zip->open($disk->path($path), \ZipArchive::RDONLY);
        if ($opened !== true) {
            return $this->row('ไฟล์ล่าสุดสมบูรณ์', 'เปิดไฟล์ไม่ได้', self::ERROR, 'ไฟล์ ZIP อาจเสียหาย ควรสำรองใหม่');
        }

        $entries = $zip->numFiles;
        $zip->close();

        return $entries > 0
            ? $this->row('ไฟล์ล่าสุดสมบูรณ์', "สมบูรณ์ ({$entries} ไฟล์ในชุด)", self::OK)
            : $this->row('ไฟล์ล่าสุดสมบูรณ์', 'ไฟล์ว่างเปล่า', self::ERROR, 'ไฟล์ ZIP ไม่มีข้อมูล ควรสำรองใหม่');
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function backgroundRows(): array
    {
        $rows = [];

        $heartbeat = Cache::get('scheduler_last_heartbeat');
        if (! $heartbeat) {
            $rows[] = $this->row('Cron Scheduler', 'ไม่เคยทำงาน', self::ERROR, 'ตั้ง Cron ให้เรียก php artisan schedule:run ทุก 1 นาที ในโฟลเดอร์ของเว็บนี้');
        } else {
            $beatAt = Carbon::parse($heartbeat)->timezone(self::TIMEZONE);
            $seconds = (int) $beatAt->diffInSeconds(now());
            $status = $seconds <= 120 ? self::OK : ($seconds <= 300 ? self::WARNING : self::ERROR);
            $rows[] = $this->row(
                'Cron Scheduler',
                'ทำงานล่าสุด '.$beatAt->format('H:i:s').' น.',
                $status,
                $beatAt->locale('th')->diffForHumans().($status === self::OK ? ' · แจ้งเตือน SLA และ Backup ทำงานตามเวลา' : ' · SLA, Backup และการล้าง Audit Log จะไม่ทำงาน')
            );
        }

        $queue = (string) config('queue.default');
        $rows[] = $this->row('ระบบคิว (QUEUE_CONNECTION)', $queue, self::OK, $queue === 'sync' ? 'ส่งอีเมลทันทีระหว่างคำขอ' : 'อีเมลแจ้งเตือนถูกส่งผ่านคิว ต้องมี queue worker');

        if ($queue === 'database' && Schema::hasTable('jobs')) {
            $pending = DB::table('jobs')->count();
            $oldest = DB::table('jobs')->min('created_at');
            $oldestMinutes = $oldest ? (int) Carbon::createFromTimestamp((int) $oldest)->diffInMinutes(now()) : 0;
            $status = $pending === 0 || $oldestMinutes <= 5 ? self::OK : self::ERROR;
            $rows[] = $this->row(
                'งานค้างในคิว',
                $pending === 0 ? 'ไม่มี' : number_format($pending)." งาน (เก่าสุด {$oldestMinutes} นาที)",
                $status,
                $status === self::OK ? '' : 'ไม่มี queue worker ทำงาน อีเมลแจ้งเตือนจึงไม่ถูกส่ง'
            );
        }

        if (Schema::hasTable('failed_jobs')) {
            $failed = DB::table('failed_jobs')->count();
            $rows[] = $this->row(
                'งานที่ล้มเหลว (failed_jobs)',
                $failed === 0 ? 'ไม่มี' : number_format($failed).' งาน',
                $failed === 0 ? self::OK : self::WARNING,
                $failed === 0 ? '' : 'ดูสาเหตุด้วย php artisan queue:failed'
            );
        }

        return $rows;
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function storageRows(): array
    {
        $rows = [];

        $free = @disk_free_space(base_path());
        $total = @disk_total_space(base_path());
        if ($free !== false && $total !== false && $total > 0) {
            $percent = $free / $total * 100;
            $rows[] = $this->row(
                'พื้นที่ดิสก์คงเหลือ',
                $this->humanSize((int) $free).' จาก '.$this->humanSize((int) $total).' ('.round($percent).'%)',
                $percent >= 20 ? self::OK : ($percent >= 10 ? self::WARNING : self::ERROR),
                $percent >= 20 ? '' : 'พื้นที่ใกล้เต็ม Backup และไฟล์แนบอาจบันทึกไม่ได้'
            );
        } else {
            $rows[] = $this->row('พื้นที่ดิสก์คงเหลือ', 'ตรวจไม่ได้', self::INFO);
        }

        $writable = is_writable(storage_path()) && is_writable(base_path('bootstrap/cache'));
        $rows[] = $this->row(
            'โฟลเดอร์ storage เขียนได้',
            $writable ? 'ได้' : 'ไม่ได้',
            $writable ? self::OK : self::ERROR,
            $writable ? '' : 'อัปโหลดไฟล์แนบ, log และ cache จะล้มเหลว'
        );

        if (PHP_OS_FAMILY !== 'Windows') {
            $worldWritable = (fileperms(storage_path()) & 0o002) !== 0;
            $rows[] = $this->row(
                'สิทธิ์โฟลเดอร์ storage',
                substr(sprintf('%o', fileperms(storage_path())), -3),
                $worldWritable ? self::WARNING : self::OK,
                $worldWritable ? 'ผู้ใช้ทุกคนบนเครื่องเขียนได้ (777) ควรปรับเป็น 775' : ''
            );
        }

        $unusable = collect(['attachments', 'comments'])
            ->map(fn (string $folder): string => storage_path('app/private/'.$folder))
            ->filter(fn (string $path): bool => is_dir($path) && ! (is_readable($path) && is_writable($path) && is_executable($path)))
            ->map(fn (string $path): string => basename($path))
            ->values();
        $rows[] = $this->row(
            'โฟลเดอร์ไฟล์แนบ (attachments, comments)',
            $unusable->isEmpty() ? 'อ่าน/เขียนได้' : 'เข้าไม่ได้: '.$unusable->implode(', '),
            $unusable->isEmpty() ? self::OK : self::ERROR,
            $unusable->isEmpty() ? '' : 'เว็บเปิดหรืออัปโหลดไฟล์แนบไม่ได้ ปรับสิทธิ์เป็น chmod 2770'
        );

        $linked = is_link(public_path('storage')) || is_dir(public_path('storage'));
        $rows[] = $this->row(
            'ลิงก์ไฟล์แนบ (storage:link)',
            $linked ? 'มี' : 'ไม่มี',
            $linked ? self::OK : self::ERROR,
            $linked ? '' : 'รูปไฟล์แนบจะเปิดไม่ได้ รัน php artisan storage:link'
        );

        $logPath = storage_path('logs/laravel.log');
        $logSize = is_file($logPath) ? (int) filesize($logPath) : 0;
        $rows[] = $this->row(
            'ขนาดไฟล์ log ของแอป',
            $this->humanSize($logSize),
            $logSize <= 100 * 1024 * 1024 ? self::OK : self::WARNING,
            $logSize <= 100 * 1024 * 1024 ? '' : 'ไฟล์ log ใหญ่เกิน 100 MB ควรเปลี่ยนเป็น LOG_STACK=daily'
        );

        return $rows;
    }

    /**
     * @return array{commit: string, branch: ?string}|null
     */
    private function gitRevision(): ?array
    {
        $gitDir = base_path('.git');
        if (is_file($gitDir) && preg_match('/^gitdir:\s*(.+)$/m', (string) @file_get_contents($gitDir), $match)) {
            $gitDir = trim($match[1]);
        }

        $head = trim((string) @file_get_contents($gitDir.'/HEAD'));
        if ($head === '') {
            return null;
        }

        if (! str_starts_with($head, 'ref:')) {
            return ['commit' => substr($head, 0, 7), 'branch' => null];
        }

        $ref = trim(substr($head, 4));
        $branch = str_replace('refs/heads/', '', $ref);
        $commit = trim((string) @file_get_contents($gitDir.'/'.$ref));

        if ($commit === '') {
            foreach (explode("\n", (string) @file_get_contents($gitDir.'/packed-refs')) as $line) {
                if (str_ends_with(trim($line), ' '.$ref)) {
                    $commit = strtok($line, ' ');
                    break;
                }
            }
        }

        return $commit !== '' ? ['commit' => substr($commit, 0, 7), 'branch' => $branch] : null;
    }

    private function databaseSize(string $driver): ?int
    {
        try {
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $bytes = DB::selectOne(
                    'SELECT SUM(data_length + index_length) AS size FROM information_schema.tables WHERE table_schema = ?',
                    [DB::connection()->getDatabaseName()]
                )?->size;

                return $bytes !== null ? (int) $bytes : null;
            }

            if ($driver === 'sqlite') {
                $path = (string) config('database.connections.sqlite.database');

                return is_file($path) ? (int) filesize($path) : null;
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }

    private function pendingMigrations(): ?int
    {
        $migrator = app('migrator');
        if (! $migrator->repositoryExists()) {
            return null;
        }

        $files = $migrator->getMigrationFiles(array_merge($migrator->paths(), [database_path('migrations')]));
        $ran = $migrator->getRepository()->getRan();

        return count(array_diff(array_keys($files), $ran));
    }

    private function lastLine(string $path): ?string
    {
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (! $lines) {
            return null;
        }

        return trim((string) end($lines));
    }

    private function humanSize(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $power = $bytes > 0 ? min((int) floor(log($bytes, 1024)), count($units) - 1) : 0;

        return round($bytes / (1024 ** $power), 1).' '.$units[$power];
    }

    /**
     * @param  array<int, array<string, string>>  $rows
     * @return array<string, mixed>
     */
    private function section(string $key, string $title, array $rows): array
    {
        return [
            'key' => $key,
            'title' => $title,
            'status' => $this->worst(array_column($rows, 'status')),
            'rows' => $rows,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function row(string $label, string $value, string $status, string $hint = ''): array
    {
        return compact('label', 'value', 'status', 'hint');
    }

    /**
     * @param  array<int, string>  $statuses
     */
    private function worst(array $statuses): string
    {
        $worst = self::OK;
        foreach ($statuses as $status) {
            if ($this->severity($status) > $this->severity($worst)) {
                $worst = $status;
            }
        }

        return $worst;
    }

    private function severity(string $status): int
    {
        return match ($status) {
            self::ERROR => 2,
            self::WARNING => 1,
            default => 0,
        };
    }
}
