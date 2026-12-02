<?php

namespace App\Providers;

use App\Models\Setting;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * เมื่อ APP_URL เป็น https ให้สร้างลิงก์ทั้งระบบ (route, asset, Inertia) เป็น https เสมอ
     * กันปัญหา Mixed Content กรณี Proxy ไม่ได้ส่ง X-Forwarded-Proto มาให้
     */
    private function forceHttpsWhenConfigured(): void
    {
        if (str_starts_with(strtolower((string) config('app.url')), 'https://')) {
            URL::forceScheme('https');
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->forceHttpsWhenConfigured();

        Event::listen(
            Login::class,
            function ($event) {
                // อย่าบันทึก last_login_at หากเป็นการสลับสิทธิ์ (Impersonate / Login As)
                if (session()->has('impersonated_by')) {
                    return;
                }

                // บันทึก last_login_at เฉพาะผู้ใช้งานที่ยืนยันอีเมลแล้วเท่านั้น
                if ($event->user && $event->user->hasVerifiedEmail()) {
                    $event->user->update(['last_login_at' => now()]);
                }
            }
        );

        // โหลดข้อมูล White-Labeling & Corporate Branding ให้ใช้งานร่วมกันทั่วทั้งระบบ
        try {
            if (Schema::hasTable('settings')) {
                $branding = Setting::getBranding();
                view()->share('branding', $branding);
                if (! empty($branding['app_name'])) {
                    config(['app.name' => $branding['app_name']]);
                }
            }
        } catch (\Throwable $e) {
            // ป้องกันข้อผิดพลาดระหว่างรัน CLI หรือ Migration
        }

        // นำการตั้งค่า SMTP จากฐานข้อมูล (หากมีกำหนดไว้) มาใช้ในระบบส่งอีเมลอัตโนมัติ
        try {
            if (Schema::hasTable('settings')) {
                $smtpHost = Setting::where('key', 'smtp_host')->value('value');
                if (! empty($smtpHost) && $smtpHost !== 'smtp.mailtrap.io') {
                    $smtpPort = Setting::where('key', 'smtp_port')->value('value') ?: 587;
                    $smtpUsername = Setting::where('key', 'smtp_username')->value('value');
                    $smtpPassword = Setting::where('key', 'smtp_password')->value('value');
                    $smtpEncryption = Setting::where('key', 'smtp_encryption')->value('value');
                    $smtpFromAddress = Setting::where('key', 'smtp_from_address')->value('value');

                    $encryption = strtolower(trim((string) $smtpEncryption));
                    if ($encryption === 'none' || $encryption === 'null' || $encryption === '') {
                        $encryption = null;
                    }

                    config([
                        'mail.default' => 'smtp',
                        'mail.mailers.smtp.transport' => 'smtp',
                        'mail.mailers.smtp.host' => $smtpHost,
                        'mail.mailers.smtp.port' => (int) $smtpPort,
                        'mail.mailers.smtp.encryption' => $encryption,
                        'mail.mailers.smtp.username' => $smtpUsername,
                        'mail.mailers.smtp.password' => $smtpPassword,
                    ]);

                    $fromAddress = ! empty($smtpFromAddress) ? $smtpFromAddress : $smtpUsername;
                    if (! empty($fromAddress)) {
                        config([
                            'mail.from.address' => $fromAddress,
                            'backup.notifications.mail.from.address' => $fromAddress,
                        ]);
                    }
                }
            }

            // หากไม่มีการระบุ BACKUP_NOTIFICATION_EMAIL ให้ปิด notification ทั้งหมดเพื่อป้องกัน SMTP Error
            // (config/backup.php กำหนดช่องทางเป็นค่าว่างเมื่อไม่ได้ตั้ง BACKUP_NOTIFICATION_EMAIL จึงตรวจจาก config แทน env() เพื่อรองรับ config:cache)
            if (empty(array_filter(config('backup.notifications.notifications', [])))) {
                config(['backup.notifications.notifications' => []]);
            }
        } catch (\Throwable $e) {
            // ป้องกันข้อผิดพลาดระหว่างรันคำสั่ง CLI หรือ Migration
        }
    }
}
