<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class DemotedFromItStaffNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('ITDeskService - บทบาทของคุณถูกปรับเป็นผู้ใช้ทั่วไป')
            ->greeting('สวัสดี '.$notifiable->name.',')
            ->line('บัญชีของคุณถูกปรับบทบาทกลับเป็นผู้ใช้ทั่วไป และถูกปลดออกจากทีม IT ทั้งหมดแล้ว')
            ->line('คุณยังสามารถแจ้งปัญหาและติดตามใบงานของตนเองได้ตามปกติ')
            ->action('เข้าสู่ระบบ', route('login'))
            ->line('หากมีข้อสงสัย กรุณาติดต่อผู้ดูแลระบบ');
    }
}
