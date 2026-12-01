<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Attachment extends Model
{
    protected $guarded = [];

    /**
     * URL สำหรับเปิดไฟล์ผ่าน Route ที่ตรวจสิทธิ์ (ไม่เปิดเผย path จริงบน storage)
     *
     * @var list<string>
     */
    protected $appends = ['url'];

    protected $hidden = ['file_path'];

    public function getUrlAttribute(): string
    {
        return route('files.attachment', $this->id);
    }

    public function attachable()
    {
        return $this->morphTo();
    }
}
