<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PromotedToItStaffNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $roleLabel, public ?string $teamName = null) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject('ITDeskService - คุณได้รับการเลื่อนขั้นเป็นทีมงาน IT')
            ->greeting('สวัสดี '.$notifiable->name.',')
            ->line('บัญชีของคุณได้รับการเลื่อนขั้นเป็นทีมงาน IT ในบทบาท: '.$this->roleLabel);

        if ($this->teamName !== null) {
            $message->line('ทีมที่สังกัด: '.$this->teamName);
        }

        return $message
            ->action('เข้าสู่ระบบ', route('login'))
            ->line('หากมีข้อสงสัย กรุณาติดต่อผู้ดูแลระบบ');
    }
}
