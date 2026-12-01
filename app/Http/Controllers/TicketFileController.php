<?php

namespace App\Http\Controllers;

use App\Models\Attachment;
use App\Models\HelpdeskCase;
use App\Models\TicketComment;
use App\Services\TicketFileService;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * เปิดไฟล์แนบของใบงานโดยตรวจสิทธิ์เดียวกับการเปิดดูใบงาน
 */
class TicketFileController extends Controller
{
    public function __construct(private readonly TicketFileService $files) {}

    public function attachment(Attachment $attachment): BinaryFileResponse
    {
        $ticket = $attachment->attachable;
        abort_unless($ticket instanceof HelpdeskCase, 404);
        $this->authorizeTicket($ticket);

        return $this->files->response($attachment->file_path);
    }

    public function comment(TicketComment $comment): BinaryFileResponse
    {
        $ticket = $comment->case;
        abort_unless($ticket instanceof HelpdeskCase && $comment->attachment_path, 404);
        $this->authorizeTicket($ticket);

        return $this->files->response($comment->attachment_path);
    }

    /**
     * ไฟล์แนบรูปแบบเก่าที่เก็บไว้ในคอลัมน์ helpdesk_cases.attachment_path
     */
    public function legacy(HelpdeskCase $ticket): BinaryFileResponse
    {
        abort_unless($ticket->attachment_path, 404);
        $this->authorizeTicket($ticket);

        return $this->files->response($ticket->attachment_path);
    }

    private function authorizeTicket(HelpdeskCase $ticket): void
    {
        abort_unless($ticket->isVisibleTo(Auth::user()), 403, 'คุณไม่มีสิทธิ์เปิดไฟล์แนบของใบงานนี้');
    }
}
