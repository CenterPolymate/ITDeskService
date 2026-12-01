<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TicketComment extends Model
{
    use HasFactory;

    protected $fillable = [
        'helpdesk_case_id',
        'user_id',
        'message',
        'attachment_path',
    ];

    /**
     * @var list<string>
     */
    protected $appends = ['attachment_url'];

    /**
     * URL สำหรับเปิดรูปแนบผ่าน Route ที่ตรวจสิทธิ์ (null หากไม่มีไฟล์แนบ)
     */
    public function getAttachmentUrlAttribute(): ?string
    {
        return $this->attachment_path ? route('files.comment', $this->id) : null;
    }

    public function case()
    {
        return $this->belongsTo(HelpdeskCase::class, 'helpdesk_case_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
