<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Company;
use App\Models\HelpdeskCase;
use App\Models\Team;
use App\Models\User;
use App\Services\SlaService;
use App\Services\TicketFileService;
use App\Services\TicketNumberService;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response;

class TicketController extends Controller
{
    /**
     * ฟิลด์ของผู้ใช้ที่อนุญาตให้ส่งไปหน้ารายละเอียดใบงาน
     */
    private const PUBLIC_USER_COLUMNS = ['users.id', 'users.name', 'users.role'];

    /**
     * ความสัมพันธ์ของใบงานที่ชี้ไปยังผู้ปฏิบัติงานแต่ละขั้นตอน
     */
    private const ACTOR_RELATIONS = [
        'analyzingBy', 'inProgressBy', 'resolvedBy', 'assignedBy', 'approvedBy', 'closedBy',
        'cancelledBy', 'pcarOpenedBy', 'pcarAnalyzedBy', 'pcarClosedBy', 'pcarCancelledBy',
    ];

    /**
     * ป้ายกลางที่แสดงแทนชื่อเจ้าหน้าที่ในมุมมองของผู้ใช้ทั่วไป
     */
    private const STAFF_DISPLAY_NAME = 'ทีมงานไอที';

    /**
     * Show the form for creating a new ticket.
     */
    public function create(): Response|RedirectResponse
    {
        if (Auth::user()->role !== 'user') {
            return redirect()->route('dashboard')->with('error', 'เฉพาะผู้ใช้งานทั่วไป (User) เท่านั้นที่มีสิทธิ์เปิดใบงานแจ้งซ่อม');
        }

        return Inertia::render('Tickets/Create');
    }

    /**
     * Store a newly created ticket in storage.
     */
    public function store(Request $request): RedirectResponse
    {
        if (Auth::user()->role !== 'user') {
            abort(403, 'เฉพาะผู้ใช้งานทั่วไป (User) เท่านั้นที่มีสิทธิ์เปิดใบงานแจ้งซ่อม');
        }

        $request->validate([
            'title' => 'required|string|max:100',
            'description' => 'required|string|max:400',
            'location' => 'required|string|max:255',
            'requester_phone' => ['required', 'string', 'regex:/^(0[0-9]{9}|0[0-9]{2}-[0-9]{3}-[0-9]{4})$/'],
            'actual_user_name' => 'nullable|string|max:100',
            'machine_name' => 'nullable|string|max:100',
            'machine_code' => 'nullable|string|max:50',
            'is_machine_stopped' => 'required|boolean',
            'attachments' => 'nullable|array|max:2',
            'attachments.*' => 'file|mimes:jpg,jpeg,png|max:5120', // 5MB max per file
        ], [
            'location.required' => 'กรุณาระบุสถานที่/จุดที่เกิดปัญหา',
            'requester_phone.required' => 'กรุณากรอกเบอร์โทรศัพท์ติดต่อกลับ',
            'requester_phone.regex' => 'กรุณากรอกเบอร์โทรศัพท์ตัวเลข 10 หลัก (เช่น 0812345678)',
            'is_machine_stopped.required' => 'กรุณาระบุสถานะเครื่องจักร ณ ปัจจุบัน',
            'attachments.max' => 'แนบรูปภาพได้สูงสุด 2 รูปเท่านั้น',
        ]);

        $user = Auth::user();

        $companyModel = Company::where('name', $user->company)->first();
        $slaType = $companyModel ? $companyModel->sla_type : '8x5';
        $slaService = app(SlaService::class);

        // Create Case พร้อมเลขที่ใบงาน IT-YYYYMM-XXXX (กันเลขชนเมื่อเปิดเคสพร้อมกัน)
        $ticket = app(TicketNumberService::class)->createTicket([
            'title' => $request->title,
            'description' => $request->description,
            'category' => $request->category ?? 'Other',
            'priority' => 'medium', // Default priority for user submissions
            'status' => 'pending',
            'requester_name' => $user->name,
            'requester_email' => $user->email,
            'requester_phone' => $request->requester_phone,
            'actual_user_name' => $request->actual_user_name,
            'machine_name' => $request->machine_name,
            'machine_code' => $request->machine_code,
            'is_machine_stopped' => $request->is_machine_stopped !== null ? filter_var($request->is_machine_stopped, FILTER_VALIDATE_BOOLEAN) : null,
            'user_id' => $user->id,
            'company' => $user->company,
            'department' => $user->department,
            'location' => $request->location,
            'sla_due_at' => $slaService->calculateDueDate(now(), 4, $slaType),
        ]);

        // Handle File Upload (Max 2 files)
        if ($request->hasFile('attachments')) {
            foreach ($request->file('attachments') as $file) {
                // เก็บบน disk ส่วนตัว เปิดได้เฉพาะผ่าน Route ที่ตรวจสิทธิ์ (files.attachment)
                $path = app(TicketFileService::class)->store($file, 'attachments');
                $ticket->attachments()->create([
                    'file_path' => $path,
                    'file_name' => $file->getClientOriginalName(),
                    'mime_type' => $file->getMimeType(),
                    'file_size' => $file->getSize(),
                ]);
            }
        }

        // Send Notification
        // $user->notify(new \App\Notifications\TicketCreated($ticket)); // TBD: Wait for user approval for Email/Line

        return redirect()->route('dashboard')->with('success', "เปิดใบงานใหม่สำเร็จ! หมายเลข Ticket: {$ticket->ticket_no}");
    }

    /**
     * Display the specified ticket.
     */
    public function show(string $id): Response
    {
        // ส่งเฉพาะฟิลด์ของผู้ใช้ที่หน้าเว็บใช้จริง (ไม่ส่งอีเมล เบอร์โทร line_user_id หรือเวลาล็อกอินของเจ้าหน้าที่)
        $userColumns = fn ($query) => $query->select(self::PUBLIC_USER_COLUMNS);
        $teamColumns = fn ($query) => $query->select(['teams.id', 'teams.name', 'teams.code']);

        $ticket = HelpdeskCase::with([
            'attachments',
            'parts',
            'comments.user' => $userColumns,
            'analyzingBy' => $userColumns,
            'analyzingBy.teams' => $teamColumns,
            'inProgressBy' => $userColumns,
            'inProgressBy.teams' => $teamColumns,
            'resolvedBy' => $userColumns,
            'resolvedBy.teams' => $teamColumns,
            'assignedBy' => $userColumns,
            'assignedBy.teams' => $teamColumns,
            'approvedBy' => $userColumns,
            'closedBy' => $userColumns,
            'cancelledBy' => $userColumns,
            'pcarOpenedBy' => $userColumns,
            'pcarAnalyzedBy' => $userColumns,
            'pcarClosedBy' => $userColumns,
            'pcarCancelledBy' => $userColumns,
        ])->findOrFail($id);

        // Check if user has permission to view
        $user = Auth::user();
        if (! $ticket->isVisibleTo($user)) {
            abort(403, 'Unauthorized action.');
        }

        // User Timeline Privacy: ผู้ใช้ทั่วไปต้องไม่ได้รับชื่อจริงของเจ้าหน้าที่ใน props เลย (ไม่ใช่แค่ซ่อนบนหน้าจอ)
        if ($user->role === 'user') {
            $this->maskStaffIdentities($ticket);
        }

        // Tier 2 technicians should not see CSAT rating and feedback
        $tier2Roles = ['technician', 'team_hardware', 'team_network', 'team_software'];
        if (in_array($user->role, $tier2Roles, true)) {
            $ticket->makeHidden(['rating', 'feedback']);
        }

        $categories = Category::where('is_active', true)->orderBy('name')->get(['id', 'name']);
        $teams = Team::where('is_active', true)->orderBy('name')->get(['id', 'name', 'code']);

        return Inertia::render('Tickets/Show', compact('ticket', 'categories', 'teams'));
    }

    /**
     * Print the specified ticket report (P-CAR Form).
     */
    public function print(string $id): View|Factory
    {
        $ticket = HelpdeskCase::with([
            'analyzingBy',
            'inProgressBy',
            'resolvedBy',
            'closedBy',
            'cancelledBy',
            'pcarOpenedBy',
            'pcarAnalyzedBy',
            'pcarClosedBy',
            'pcarCancelledBy',
        ])->findOrFail($id);

        // Check if user has permission to view
        $user = Auth::user();
        if (! $ticket->isVisibleTo($user)) {
            abort(403, 'Unauthorized action.');
        }

        return view('tickets.print', compact('ticket'));
    }

    /**
     * Update the specified ticket (Triage & Escalate).
     */
    public function assign(Request $request, string $id): RedirectResponse
    {
        $user = Auth::user();
        if (! $user->isHelpdesk() && ! $user->isManager() && ! $user->isAdministrator()) {
            abort(403, 'เฉพาะ Helpdesk, Manager หรือ Administrator เท่านั้นที่คัดกรองและมอบหมายงานได้');
        }

        $ticket = HelpdeskCase::findOrFail($id);

        if (in_array($ticket->status, ['closed', 'cancelled'], true)) {
            return redirect()->back()->withErrors('ไม่สามารถดำเนินการได้ เนื่องจากใบงานถูกปิดหรือยกเลิกแล้ว');
        }

        if (! in_array($ticket->status, ['pending', 'assigned']) && ! is_null($ticket->escalated_to_team)) {
            $isManagerOrAdmin = in_array(Auth::user()->role, ['administrator', 'manager', 'manager_software', 'manager_network_hardware'], true);
            if (! $isManagerOrAdmin) {
                return redirect()->back()->withErrors('ไม่สามารถแก้ไขการมอบหมายงานได้ เนื่องจากทีมได้รับงานไปแล้ว');
            }
        }

        $request->validate([
            'category' => 'required|string|max:100',
            'priority' => 'required|in:urgent,high,medium,low',
            'escalated_to_team' => 'required|string',
        ], [
            'category.required' => 'กรุณาระบุหมวดหมู่ปัญหา',
            'priority.required' => 'กรุณาระบุระดับความเร่งด่วน',
            'escalated_to_team.required' => 'กรุณาเลือกทีมที่รับผิดชอบหรือส่งต่องาน',
        ]);

        // Default status update based on team
        // If escalated to a team, status becomes 'assigned'
        $status = 'assigned';
        if ($request->escalated_to_team === 'None') {
            // If helpdesk keeps it
            $request->merge(['escalated_to_team' => null]);
        }

        // Auto-create category in master table if it does not exist yet (excluding generic keywords)
        $categoryName = trim((string) $request->category);
        if ($categoryName !== '' && ! in_array(mb_strtolower($categoryName), ['other', 'อื่นๆ', 'อื่น ๆ'])) {
            Category::firstOrCreate(
                ['name' => $categoryName],
                ['is_active' => true]
            );
        }

        $updateData = [
            'category' => $categoryName,
            'priority' => $request->priority,
            'escalated_to_team' => $request->escalated_to_team === 'None' ? null : $request->escalated_to_team,
            'status' => $status,
            'assigned_at' => now(),
            'assigned_by' => Auth::id(),
        ];

        if ($status === 'in_progress') {
            $updateData['in_progress_at'] = now();
            $updateData['in_progress_by'] = Auth::id();
            $updateData['analyzing_at'] = now();
            $updateData['analyzing_by'] = Auth::id();
        } else {
            $updateData['analyzing_at'] = null;
            $updateData['analyzing_by'] = null;
            $updateData['in_progress_at'] = null;
            $updateData['in_progress_by'] = null;
            $updateData['resolved_at'] = null;
            $updateData['resolved_by'] = null;
            $updateData['analysis_notes'] = null;
            $updateData['resolution_notes'] = null;
        }

        $ticket->update($updateData);

        return redirect()->route('tickets.show', $id)->with('success', 'ประเมินและมอบหมายงานเรียบร้อยแล้ว');
    }

    /**
     * Update the ticket status by assigned team (Step 3 & 4).
     */
    public function updateStatus(Request $request, string $id): RedirectResponse
    {
        $ticket = HelpdeskCase::findOrFail($id);

        // Allow manager to 'close' (review) and allow IT team to submit 'preventive_action', 'start_preventive_measure', and 'update_notes' even if closed
        $isManager = in_array(Auth::user()->role, ['manager', 'manager_software', 'manager_network_hardware'], true);
        $isTask2Active = (bool) $ticket->requires_preventive_measure && in_array($ticket->preventive_measure, ['in_progress', 'pending_review'], true);

        if ($ticket->status === 'closed'
            && ! ($request->action === 'close' && $isManager)
            && ! in_array($request->action, ['start_preventive_measure', 'preventive_action', 'close_preventive_measure'])
            && ! ($isTask2Active && in_array($request->action, ['update_notes', 'save_notes']))
        ) {
            return redirect()->back()->withErrors('ไม่สามารถดำเนินการได้ เนื่องจากใบงานถูกปิดแล้ว');
        }

        $request->validate([
            'action' => 'required|in:start_analyzing,start_progress,save_notes,resolve,update_notes,update_analysis,accept_resolution,close,cancel,start_preventive_measure,preventive_action,close_preventive_measure',
            'resolution_notes' => 'nullable|string|max:5000',
            'analysis_notes' => 'nullable|array',
            'why_1' => 'nullable|string|max:5000',
            'why_2' => 'nullable|string|max:5000',
            'why_3' => 'nullable|string|max:5000',
            'root_cause_detail' => 'nullable|string|max:255',
            'requires_preventive_measure' => 'required_if:action,close|nullable|boolean',
            'cancellation_reason' => 'required_if:action,cancel|nullable|string|max:5000',
            'rating' => 'nullable|integer|between:1,5',
            'feedback' => 'nullable|string|max:1000',
        ], [
            'rating.integer' => 'คะแนนความพึงพอใจต้องเป็นตัวเลข 1 ถึง 5 ดาว',
            'rating.between' => 'คะแนนความพึงพอใจต้องอยู่ระหว่าง 1 ถึง 5 ดาว',
            'feedback.max' => 'ข้อเสนอแนะต้องไม่เกิน 1,000 ตัวอักษร',
            'root_cause_detail.max' => 'สาเหตุรากเหง้าต้องไม่เกิน 255 ตัวอักษร',
            'resolution_notes.max' => 'บันทึกการแก้ไขปัญหาต้องไม่เกิน 5,000 ตัวอักษร',
            'why_1.max' => 'คำตอบ Why 1ต้องไม่เกิน 5,000 ตัวอักษร',
            'why_2.max' => 'คำตอบ Why 2ต้องไม่เกิน 5,000 ตัวอักษร',
            'why_3.max' => 'คำตอบ Why 3ต้องไม่เกิน 5,000 ตัวอักษร',
            'cancellation_reason.max' => 'เหตุผลการยกเลิกต้องไม่เกิน 5,000 ตัวอักษร',
        ]);

        $stateError = $this->authorizeStatusAction((string) $request->action, Auth::user(), $ticket, $isTask2Active);
        if ($stateError !== null) {
            return redirect()->route('tickets.show', $id)->with('error', $stateError);
        }

        if ($request->action === 'start_analyzing') {
            return DB::transaction(function () use ($id) {
                $ticket = HelpdeskCase::where('id', $id)->lockForUpdate()->firstOrFail();
                $user = Auth::user();

                // 1. Permission check: Check team / role
                if ($ticket->escalated_to_team) {
                    if (! $this->belongsToAssignedTeam($user, $ticket) && ! in_array($user->role, ['administrator', 'manager', 'manager_software', 'manager_network_hardware'])) {
                        return redirect()->route('tickets.show', $id)
                            ->with('error', 'ไม่อนุญาต: ใบงานนี้ถูกมอบหมายให้ทีม '.$ticket->escalated_to_team.' เท่านั้น');
                    }
                } else {
                    if (! in_array($user->role, ['helpdesk', 'administrator', 'manager', 'manager_software', 'manager_network_hardware'])) {
                        return redirect()->route('tickets.show', $id)
                            ->with('error', 'ไม่อนุญาต: ใบงานนี้อยู่ในความรับผิดชอบของ Helpdesk');
                    }
                }

                // 2. Status guard: Must be in 'assigned' status
                if ($ticket->status !== 'assigned') {
                    $investigator = $ticket->analyzingBy?->name ?? 'เจ้าหน้าที่ท่านอื่น';

                    return redirect()->route('tickets.show', $id)
                        ->with('error', "ไม่สามารถเริ่มสืบสภาพได้ เนื่องจากใบงานนี้อยู่ในสถานะ \"{$ticket->status_label}\" แล้ว (ผู้ดำเนินการ: {$investigator})");
                }

                // 3. Ownership guard: Check if analyzing_by is already set
                if (! empty($ticket->analyzing_by)) {
                    $investigator = $ticket->analyzingBy?->name ?? 'เจ้าหน้าที่ท่านอื่น';

                    return redirect()->route('tickets.show', $id)
                        ->with('error', "ใบงานนี้มีผู้เริ่มดำเนินการสืบสภาพแล้ว โดยคุณ {$investigator}");
                }

                $ticket->update([
                    'status' => 'analyzing',
                    'analyzing_at' => now(),
                    'analyzing_by' => $user->id,
                ]);

                return redirect()->route('tickets.show', $id)->with('success', 'เริ่มดำเนินการสืบสภาพแล้ว');
            });
        } elseif ($request->action === 'update_analysis') {
            return DB::transaction(function () use ($id, $request) {
                $ticket = HelpdeskCase::where('id', $id)->lockForUpdate()->firstOrFail();

                if ($ticket->status !== 'analyzing') {
                    return redirect()->route('tickets.show', $id)
                        ->with('error', "ไม่สามารถบันทึกการสืบสภาพได้ เนื่องจากใบงานไม่ได้อยู่ในสถานะสืบสภาพ (สถานะปัจจุบัน: {$ticket->status_label})");
                }

                $updateData = [
                    'why_1' => $request->why_1,
                    'why_2' => $request->why_2,
                    'why_3' => $request->why_3,
                    'root_cause_detail' => $request->root_cause_detail,
                    // Preserve the initial investigator! Only fallback to Auth::id() if never set
                    'analyzing_by' => $ticket->analyzing_by ?: Auth::id(),
                ];

                // If root cause is filled, automatically transition to in_progress
                if (! empty($request->root_cause_detail)) {
                    $updateData['status'] = 'in_progress';
                    $updateData['in_progress_at'] = now();
                    $updateData['in_progress_by'] = Auth::id();
                    $message = 'บันทึกสาเหตุรากเหง้าเรียบร้อย ระบบได้เริ่มนับเวลาการแก้ไขแล้ว';
                } else {
                    $message = 'บันทึกข้อมูลสืบสภาพเบื้องต้นแล้ว (กรุณาระบุสาเหตุรากเหง้าเพื่อเริ่มการแก้ไข)';
                }

                $ticket->update($updateData);

                return redirect()->route('tickets.show', $id)->with('success', $message);
            });
        } elseif ($request->action === 'save_notes') {
            $ticket->update([
                'resolution_notes' => $request->resolution_notes,
            ]);

            return redirect()->route('tickets.show', $id)->with('success', 'บันทึกข้อมูลการแก้ไขปัญหาเฉพาะหน้าเรียบร้อยแล้ว (สถานะยังคงเป็น: กำลังดำเนินการแก้ไข)');
        } elseif ($request->action === 'resolve') {
            $resolutionNotes = $request->resolution_notes ?: $ticket->resolution_notes;
            if (empty(trim((string) $resolutionNotes))) {
                return back()->with('error', 'กรุณาระบุบันทึกการแก้ไขปัญหาเฉพาะหน้าก่อนส่งมอบงาน');
            }

            $updateData = [
                'status' => 'resolved',
                'resolution_notes' => $resolutionNotes,
                'resolved_at' => now(),
                'resolved_by' => Auth::id(),
            ];

            if (is_null($ticket->in_progress_at)) {
                $updateData['in_progress_at'] = now();
                $updateData['in_progress_by'] = Auth::id();
            }
            if (is_null($ticket->analyzing_at) && is_null($ticket->escalated_to_team)) {
                $updateData['analyzing_at'] = now();
                $updateData['analyzing_by'] = Auth::id();
            }

            $ticket->update($updateData);

            if ($request->has('parts') && is_array($request->parts)) {
                foreach ($request->parts as $part) {
                    if (! empty($part['part_name']) && ! empty($part['quantity']) && ! empty($part['unit'])) {
                        $ticket->parts()->create([
                            'part_name' => $part['part_name'],
                            'quantity' => $part['quantity'],
                            'unit' => $part['unit'],
                            'document_no' => $part['document_no'] ?? null,
                            'vendor' => $part['vendor'] ?? null,
                            'unit_price' => $part['unit_price'] ?? null,
                            'remarks' => $part['remarks'] ?? null,
                        ]);
                    }
                }
            }

            return redirect()->route('tickets.show', $id)->with('success', 'ส่งมอบงานให้ผู้แจ้งเรียบร้อยแล้ว ใบงานเข้าสู่สถานะ: รอผู้แจ้งกดรับงาน');
        } elseif ($request->action === 'update_notes') {
            $updateData = [
                'resolution_notes' => $request->resolution_notes,
                'why_1' => $request->why_1,
                'why_2' => $request->why_2,
                'why_3' => $request->why_3,
                'root_cause_detail' => $request->root_cause_detail,
            ];

            if ($ticket->preventive_measure === 'pending_review') {
                $updateData['pcar_analyzed_at'] = now();
            }

            $ticket->update($updateData);

            // Sync parts if provided
            if ($request->has('parts')) {
                $ticket->parts()->delete();
                if (is_array($request->parts)) {
                    foreach ($request->parts as $part) {
                        if (! empty($part['part_name']) && ! empty($part['quantity']) && ! empty($part['unit'])) {
                            $ticket->parts()->create([
                                'part_name' => $part['part_name'],
                                'quantity' => $part['quantity'],
                                'unit' => $part['unit'],
                                'document_no' => $part['document_no'] ?? null,
                                'vendor' => $part['vendor'] ?? null,
                                'unit_price' => $part['unit_price'] ?? null,
                                'remarks' => $part['remarks'] ?? null,
                            ]);
                        }
                    }
                }
            }

            return redirect()->route('tickets.show', $id)->with('success', 'อัปเดตข้อมูลสำเร็จแล้ว');
        } elseif ($request->action === 'accept_resolution') {
            $isRequester = Auth::user()->email === $ticket->requester_email;
            $isHelpdesk = Auth::user()->role === 'helpdesk';

            if (! $isRequester && $isHelpdesk) {
                if ($ticket->resolved_at && now()->lessThan($ticket->resolved_at->copy()->addMinutes(5))) {
                    return back()->with('error', 'Helpdesk สามารถกดยืนยันแทนผู้แจ้งได้เมื่อเวลาผ่านไปแล้ว 5 นาทีเท่านั้น');
                }
            }

            $updateData = [
                'approved_at' => now(),
                'approved_by' => Auth::id(),
            ];

            // ผู้แจ้งต้องให้คะแนน CSAT ทุกครั้งที่กดยืนยันรับงานเอง (Helpdesk ที่กดแทนไม่ต้องให้คะแนน)
            if ($isRequester) {
                if (! $request->filled('rating')) {
                    return back()->withErrors(['rating' => 'กรุณาให้คะแนนความพึงพอใจ (1-5 ดาว) ก่อนยืนยันรับงาน']);
                }

                $updateData['rating'] = (int) $request->rating;
                $updateData['feedback'] = $request->feedback;
            }

            $updateData['status'] = 'closed';
            $updateData['closed_at'] = now();
            $updateData['closed_by'] = Auth::id();
            $msg = 'รับทราบการแก้ไขและปิดใบงานเรียบร้อยแล้ว';

            $ticket->update($updateData);

            return redirect()->route('tickets.show', $id)->with('success', $msg);
        } elseif ($request->action === 'cancel') {
            $isRequester = Auth::user()->email === $ticket->requester_email;
            $isHelpdesk = Auth::user()->role === 'helpdesk';
            $isManager = str_contains(Auth::user()->role, 'manager');

            if (! $isRequester && ! $isHelpdesk && ! $isManager) {
                return back()->with('error', 'คุณไม่มีสิทธิ์ยกเลิกใบงานนี้');
            }

            if (in_array($ticket->status, ['resolved', 'approved', 'closed', 'cancelled'])) {
                return back()->with('error', 'ไม่สามารถยกเลิกเคสในสถานะปัจจุบันได้');
            }

            $ticket->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancelled_by' => Auth::id(),
                'cancellation_reason' => $request->cancellation_reason,
            ]);

            $cancellerName = Auth::user()->name;
            $ticket->comments()->create([
                'user_id' => Auth::id(),
                'message' => "⛔ [ระบบ] ใบงานนี้ถูกยกเลิกโดย {$cancellerName} เนื่องจาก: {$request->cancellation_reason}",
            ]);

            return redirect()->route('tickets.show', $id)->with('success', 'ยกเลิกเคสเรียบร้อยแล้ว');
        } elseif ($request->action === 'close') {
            // Lock if Task 2 is already completed and closed
            if ($ticket->preventive_measure === 'done') {
                return redirect()->route('tickets.show', $id)
                    ->with('error', 'ไม่อนุญาต: มาตรการป้องกัน (Task 2) ได้ถูกตรวจสอบและปิดกระบวนการเรียบร้อยแล้ว ไม่สามารถแก้ไขได้');
            }

            $updateData = [
                'requires_preventive_measure' => (bool) $request->requires_preventive_measure,
            ];

            if ($request->requires_preventive_measure == 1) {
                if ($request->filled('escalated_to_team')) {
                    $updateData['escalated_to_team'] = $request->escalated_to_team;
                }

                // If ticket already has a PCAR number (was started previously), return it to in_progress (Re-activate)
                // Otherwise (never started), keep it assigned
                $updateData['preventive_measure'] = $ticket->pcar_no ? 'in_progress' : 'assigned';

                $wasCancelled = $ticket->preventive_measure === 'cancelled' || ! empty($ticket->pcar_cancellation_reason);

                // Clear any cancellation info if manager re-enables preventive measure
                $updateData['pcar_cancellation_reason'] = null;
                $updateData['pcar_cancelled_at'] = null;
                $updateData['pcar_cancelled_by'] = null;

                if ($wasCancelled) {
                    $pcarText = $ticket->pcar_no ? " (รหัส PCAR: #{$ticket->pcar_no})" : '';
                    $ticket->comments()->create([
                        'user_id' => Auth::id(),
                        'message' => "🔄 [ระบบ] หัวหน้าได้เปลี่ยนใจกลับมาเปิดดำเนินการมาตรการป้องกัน (Task 2) อีกครั้ง{$pcarText}",
                    ]);
                }
            } elseif ($request->requires_preventive_measure == 0) {
                $previouslyRequired = $ticket->requires_preventive_measure === true
                    || ! empty($ticket->pcar_no)
                    || ! empty($ticket->preventive_measure);

                if ($previouslyRequired) {
                    $request->validate([
                        'pcar_cancellation_reason' => 'required|string|min:3|max:5000',
                    ], [
                        'pcar_cancellation_reason.required' => 'กรุณาระบุเหตุผลที่ยกเลิกหรือไม่ต้องการมาตรการป้องกัน (Task 2)',
                        'pcar_cancellation_reason.min' => 'เหตุผลการยกเลิกต้องมีความยาวอย่างน้อย 3 ตัวอักษร',
                    ]);

                    $updateData['pcar_cancellation_reason'] = $request->pcar_cancellation_reason;
                    $updateData['pcar_cancelled_at'] = now();
                    $updateData['pcar_cancelled_by'] = Auth::id();
                    $updateData['preventive_measure'] = 'cancelled';

                    $pcarText = $ticket->pcar_no ? " (รหัส PCAR: #{$ticket->pcar_no})" : '';
                    $ticket->comments()->create([
                        'user_id' => Auth::id(),
                        'message' => "⚠️ [ระบบ] หัวหน้าได้ยกเลิกมาตรการป้องกัน (Task 2){$pcarText} เนื่องจาก: {$request->pcar_cancellation_reason}",
                    ]);
                } else {
                    $updateData['preventive_measure'] = null;
                }
            }

            $ticket->update($updateData);

            return redirect()->route('tickets.show', $id)->with('success', 'บันทึกการตรวจสอบของหัวหน้าเรียบร้อยแล้ว');
        } elseif ($request->action === 'start_preventive_measure') {
            $user = Auth::user();
            $tier2Roles = ['team_hardware', 'team_network', 'team_software', 'technician'];
            $isTier2 = in_array($user->role, $tier2Roles, true) || $user->teams()->exists();

            if (! $isTier2) {
                return redirect()->route('tickets.show', $id)
                    ->with('error', 'ไม่อนุญาต: สิทธิ์การกดเริ่มดำเนินการ Task 2 เป็นของช่างเฉพาะทาง (Tier 2) เท่านั้น');
            }

            if ($ticket->escalated_to_team) {
                if (! $this->belongsToAssignedTeam($user, $ticket) && ! in_array($user->role, ['administrator', 'manager', 'manager_software', 'manager_network_hardware'])) {
                    return redirect()->route('tickets.show', $id)
                        ->with('error', 'ไม่อนุญาต: ใบงาน Task 2 นี้ถูกมอบหมายให้ทีม '.$ticket->escalated_to_team.' เท่านั้น');
                }
            }

            // In Approach A: Generate PCAR number and opened timestamp upon starting Task 2
            // (คงเลข PCAR เดิมหากเคยออกแล้ว เพื่อรองรับการ Re-activate และกันเลขชนเมื่อกดพร้อมกัน)
            app(TicketNumberService::class)->assignPcarNumber($ticket, [
                'preventive_measure' => 'in_progress',
                'pcar_opened_at' => $ticket->pcar_opened_at ?: now(),
                'pcar_opened_by' => $ticket->pcar_opened_by ?: Auth::id(),
            ]);

            return redirect()->route('tickets.show', $id)->with('success', 'เริ่มดำเนินการมาตรการป้องกัน (Task 2) และสร้างรหัส PCAR '.$ticket->pcar_no.' เรียบร้อยแล้ว');
        } elseif ($request->action === 'preventive_action') {
            $ticket->update([
                'why_1' => $request->why_1,
                'why_2' => $request->why_2,
                'why_3' => $request->why_3,
                'root_cause_category' => $request->root_cause_category,
                'root_cause_detail' => $request->root_cause_detail,
                'resolution_notes' => $request->resolution_notes,
                'preventive_measure_specific' => $request->preventive_measure_specific,
                'preventive_measure_specific_due_date' => $request->preventive_measure_specific_due_date,
                'preventive_measure_systemic' => $request->preventive_measure_systemic,
                'preventive_measure_systemic_due_date' => $request->preventive_measure_systemic_due_date,
                'preventive_measure' => 'pending_review',
                'pcar_analyzed_at' => now(),
                'pcar_analyzed_by' => Auth::id(),
            ]);

            return redirect()->route('tickets.show', $id)->with('success', 'บันทึกข้อมูล Task 2 แล้ว รอหัวหน้าตรวจสอบและปิดมาตรการ');
        } elseif ($request->action === 'close_preventive_measure') {
            $ticket->update([
                'preventive_measure' => 'done',
                'pcar_closed_at' => now(),
                'pcar_closed_by' => Auth::id(),
            ]);

            return redirect()->route('tickets.show', $id)->with('success', 'ปิดมาตรการป้องกันเรียบร้อยแล้ว');
        }

        return back();
    }

    /**
     * ตรวจสิทธิ์ (Role/ทีม) และสถานะใบงานก่อนดำเนินการแต่ละ action ของ updateStatus
     * - ไม่มีสิทธิ์: abort 403
     * - สถานะไม่ถูกต้อง: คืนข้อความแจ้งเตือน (null = ผ่าน)
     */
    private function authorizeStatusAction(string $action, User $user, HelpdeskCase $ticket, bool $isTask2Active): ?string
    {
        $isRequester = $user->email === $ticket->requester_email;
        $canWork = $this->canWorkOnTicket($user, $ticket);
        $canEditNotes = $canWork || $user->isHelpdesk();
        $notesEditable = in_array($ticket->status, ['in_progress', 'resolved'], true)
            || ($ticket->status === 'closed' && $isTask2Active);

        switch ($action) {
            case 'update_analysis':
                if (! $canWork) {
                    abort(403, 'คุณไม่มีสิทธิ์บันทึกการสืบสภาพของใบงานนี้');
                }

                return null;

            case 'save_notes':
            case 'update_notes':
                if (! $canEditNotes) {
                    abort(403, 'คุณไม่มีสิทธิ์แก้ไขบันทึกการแก้ไขปัญหาของใบงานนี้');
                }

                return $notesEditable ? null : 'ไม่สามารถแก้ไขบันทึกได้ในสถานะปัจจุบันของใบงาน';

            case 'resolve':
                if (! $canWork) {
                    abort(403, 'คุณไม่มีสิทธิ์ส่งมอบงานของใบงานนี้');
                }

                return $ticket->status === 'in_progress'
                    ? null
                    : 'ส่งมอบงานได้เฉพาะใบงานที่อยู่ในสถานะกำลังดำเนินการแก้ไขเท่านั้น';

            case 'accept_resolution':
                if (! $isRequester && ! $user->isHelpdesk()) {
                    abort(403, 'เฉพาะผู้แจ้งหรือ Helpdesk เท่านั้นที่ยืนยันรับงานได้');
                }

                return $ticket->status === 'resolved'
                    ? null
                    : 'ยืนยันรับงานได้เฉพาะใบงานที่อยู่ในสถานะรอผู้แจ้งกดรับงานเท่านั้น';

            case 'close':
                if (! $user->isManager()) {
                    abort(403, 'เฉพาะหัวหน้างาน (Manager) เท่านั้นที่ตรวจสอบใบงานได้');
                }

                return $ticket->status === 'closed'
                    ? null
                    : 'หัวหน้างานตรวจสอบได้เฉพาะใบงานที่ปิดแล้วเท่านั้น';

            case 'start_preventive_measure':
                return $ticket->requires_preventive_measure
                    && in_array($ticket->preventive_measure, [null, 'assigned', 'in_progress'], true)
                    ? null
                    : 'ไม่สามารถเริ่มมาตรการป้องกัน (Task 2) ได้ในสถานะปัจจุบัน';

            case 'preventive_action':
                if (! $user->isTechnician() || ($ticket->escalated_to_team && ! $this->belongsToAssignedTeam($user, $ticket))) {
                    abort(403, 'เฉพาะช่างเฉพาะทาง (Tier 2) ของทีมที่รับผิดชอบเท่านั้นที่บันทึก Task 2 ได้');
                }

                return $ticket->requires_preventive_measure
                    && in_array($ticket->preventive_measure, ['in_progress', 'pending_review'], true)
                    ? null
                    : 'ไม่สามารถบันทึก Task 2 ได้ในสถานะปัจจุบัน';

            case 'close_preventive_measure':
                if (! $user->isManager()) {
                    abort(403, 'เฉพาะหัวหน้างาน (Manager) เท่านั้นที่ปิดมาตรการป้องกันได้');
                }

                return $ticket->preventive_measure === 'pending_review'
                    ? null
                    : 'ปิดมาตรการป้องกันได้เฉพาะเมื่อ Task 2 อยู่ในสถานะรอหัวหน้าตรวจสอบเท่านั้น';
        }

        return null;
    }

    /**
     * แทนข้อมูลเจ้าหน้าที่ (Role ที่ไม่ใช่ user) ด้วยป้ายกลาง ทั้งผู้ปฏิบัติงานทุกขั้นตอนและผู้ส่งข้อความ
     * ข้อมูลของผู้ใช้ทั่วไป (เช่น ผู้แจ้งเอง) ยังคงแสดงตามจริง
     */
    private function maskStaffIdentities(HelpdeskCase $ticket): void
    {
        $people = collect(self::ACTOR_RELATIONS)
            ->filter(fn (string $relation): bool => $ticket->relationLoaded($relation))
            ->map(fn (string $relation) => $ticket->getRelation($relation))
            ->merge($ticket->comments->pluck('user'))
            ->filter();

        foreach ($people as $person) {
            if ($person->role === 'user') {
                continue;
            }

            $person->setRawAttributes(['name' => self::STAFF_DISPLAY_NAME, 'role' => 'it_staff']);
            $person->setRelations([]);
        }
    }

    /**
     * ผู้ที่ดำเนินงานใบงานได้: Manager/Admin ทุกใบ, สมาชิกทีมที่รับเรื่อง, หรือ Helpdesk เมื่อยังไม่ส่งต่อทีม
     */
    private function canWorkOnTicket(User $user, HelpdeskCase $ticket): bool
    {
        if ($user->isAdministrator() || $user->isManager()) {
            return true;
        }

        if ($ticket->escalated_to_team) {
            return $this->belongsToAssignedTeam($user, $ticket);
        }

        return $user->isHelpdesk();
    }

    /**
     * ตรวจว่าผู้ใช้สังกัดทีมที่ใบงานถูกส่งต่อไป (รองรับ legacy role team_* และตาราง team_user)
     */
    private function belongsToAssignedTeam(User $user, HelpdeskCase $ticket): bool
    {
        $teamMap = [
            'team_hardware' => Team::where('code', 'HW')->value('name') ?? 'Hardware',
            'team_network' => Team::where('code', 'NET')->value('name') ?? 'Network production',
            'team_software' => Team::where('code', 'SW')->value('name') ?? 'Software',
        ];
        $userTeam = $teamMap[$user->role] ?? null;
        $networkNames = ['Network', 'Network production'];

        return ($userTeam !== null && $userTeam === $ticket->escalated_to_team)
            || (in_array($ticket->escalated_to_team, $networkNames, true) && in_array($userTeam, $networkNames, true))
            || $user->teams()->where('name', $ticket->escalated_to_team)->exists();
    }
}
