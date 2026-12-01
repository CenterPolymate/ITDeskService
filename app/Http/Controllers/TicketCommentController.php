<?php

namespace App\Http\Controllers;

use App\Models\HelpdeskCase;
use App\Models\TicketComment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class TicketCommentController extends Controller
{
    public function store(Request $request, string $id): RedirectResponse
    {
        $ticket = HelpdeskCase::findOrFail($id);
        $user = Auth::user();

        // ผู้ใช้ทั่วไปพูดคุยได้เฉพาะใบงานของตนเอง (สิทธิ์เดียวกับการเปิดดูรายละเอียดเคส)
        if ($user->role === 'user' && $ticket->requester_email !== $user->email) {
            abort(403, 'คุณไม่มีสิทธิ์ส่งข้อความในใบงานนี้');
        }

        if (in_array($ticket->status, ['closed', 'cancelled'], true)) {
            return redirect()->back()->with('error', 'ไม่สามารถส่งข้อความได้ เนื่องจากใบงานถูกปิดหรือยกเลิกแล้ว');
        }

        $request->validate([
            'message' => 'required_without:attachment|nullable|string',
            'attachment' => 'nullable|image|max:5120', // Images only, max 5MB
        ]);

        $path = null;
        if ($request->hasFile('attachment')) {
            $path = $request->file('attachment')->store('comments', 'public');
        }

        TicketComment::create([
            'helpdesk_case_id' => $ticket->id,
            'user_id' => Auth::id(),
            'message' => $request->message ?? '',
            'attachment_path' => $path,
        ]);

        return redirect()->back()->with('success', 'เพิ่มข้อความพูดคุยเรียบร้อยแล้ว');
    }
}
