<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\HelpdeskCase;
use App\Models\Team;
use App\Models\User;
use App\Notifications\PromotedToItStaffNotification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class NormalUserController extends Controller
{
    private function authorizeNormalUserManagers(): void
    {
        $user = request()->user();
        $allowed = ['administrator', 'helpdesk', 'manager', 'manager_software', 'manager_network_hardware'];
        if (! $user || ! in_array($user->role, $allowed, true)) {
            abort(403, 'Unauthorized action.');
        }
    }

    private function authorizeAdministratorOnly(): void
    {
        $user = request()->user();
        if (! $user || $user->role !== 'administrator') {
            abort(403, 'Unauthorized action. Only administrators can perform this action.');
        }
    }

    public function index(Request $request): Response
    {
        $this->authorizeNormalUserManagers();

        $query = User::where('role', 'user');

        if ($request->has('search') && ! empty($request->search)) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        if ($request->has('status_filter') && $request->status_filter !== '') {
            if ($request->status_filter === 'unverified') {
                $query->where('is_active', true)->whereNull('email_verified_at');
            } elseif ($request->status_filter === '1') {
                $query->where('is_active', true)->whereNotNull('email_verified_at');
            } elseif ($request->status_filter === '0') {
                $query->where('is_active', false);
            }
        }

        $sort = $request->get('sort', 'created_at');
        $direction = $request->get('direction', 'desc');

        $allowedSorts = ['name', 'email', 'company', 'department', 'is_active', 'created_at'];
        if (! in_array($sort, $allowedSorts)) {
            $sort = 'created_at';
        }
        if (! in_array($direction, ['asc', 'desc'])) {
            $direction = 'desc';
        }

        $users = $query->orderBy($sort, $direction)->paginate(10)->appends($request->query());

        $baseUsers = User::where('role', 'user');
        $availableStatuses = [
            '1' => (clone $baseUsers)->where('is_active', true)->whereNotNull('email_verified_at')->exists(),
            'unverified' => (clone $baseUsers)->where('is_active', true)->whereNull('email_verified_at')->exists(),
            '0' => (clone $baseUsers)->where('is_active', false)->exists(),
        ];

        return Inertia::render('NormalUsers/Index', [
            'users' => $users,
            'available_statuses' => $availableStatuses,
            'promotable_roles' => collect($this->promotableRoles($request->user()))->map(fn ($r) => ['value' => $r, 'label' => self::ROLE_LABELS[$r]])->values(),
            'promotable_teams' => $this->promotableTeams($request->user()),
            'filters' => [
                'search' => $request->search,
                'status_filter' => $request->status_filter,
                'sort' => $sort,
                'direction' => $direction,
            ],
        ]);
    }

    public function create(): Response
    {
        $this->authorizeAdministratorOnly();
        $companies = Company::with('departments')->where('is_active', true)->orderBy('name')->get();

        return Inertia::render('NormalUsers/Create', [
            'companies' => $companies,
        ]);
    }

    public function store(Request $request)
    {
        $this->authorizeAdministratorOnly();

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'password' => ['required', 'confirmed', Password::defaults()],
            'company' => ['required', 'string', 'exists:companies,name'],
            'department' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:20'],
        ]);

        User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'role' => 'user',
            'company' => $request->company,
            'department' => $request->department,
            'phone' => $request->phone,
            'email_verified_at' => now(),
        ]);

        return redirect()->route('normal_users.index')->with('success', 'สร้างบัญชีผู้ใช้งานทั่วไปเรียบร้อยแล้ว');
    }

    public function edit(User $normal_user): Response
    {
        $this->authorizeAdministratorOnly();
        if ($normal_user->role !== 'user') {
            abort(404);
        }

        $companies = Company::with('departments')->where('is_active', true)->orderBy('name')->get();

        return Inertia::render('NormalUsers/Edit', [
            'normal_user' => $normal_user,
            'companies' => $companies,
        ]);
    }

    public function update(Request $request, User $normal_user)
    {
        $this->authorizeAdministratorOnly();
        if ($normal_user->role !== 'user') {
            abort(404);
        }

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique('users')->ignore($normal_user->id)],
            'company' => ['required', 'string', 'exists:companies,name'],
            'department' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:20'],
            'role' => ['required', 'string', Rule::in(['user', 'helpdesk', 'technician', 'team_hardware', 'team_network', 'team_software', 'manager', 'manager_software', 'manager_network_hardware', 'administrator'])],
        ];

        if ($request->filled('password')) {
            $rules['password'] = ['required', 'confirmed', Password::defaults()];
        }

        $request->validate($rules);

        if ($request->role === 'administrator' && request()->user()->role !== 'administrator') {
            abort(403, 'Unauthorized action: only administrators can grant administrator role.');
        }

        $updateData = [
            'name' => $request->name,
            'email' => $request->email,
            'company' => $request->company,
            'department' => $request->department,
            'phone' => $request->phone,
            'is_active' => $request->has('is_active'),
            'role' => $request->role,
        ];

        if ($request->filled('password')) {
            $updateData['password'] = Hash::make($request->password);
        }

        $normal_user->update($updateData);

        return redirect()->route('normal_users.index')->with('success', 'อัปเดตข้อมูลผู้ใช้งานเรียบร้อยแล้ว');
    }

    public function destroy(User $normal_user)
    {
        // การลบ/ระงับบัญชีผู้ใช้ทั่วไปสงวนไว้เฉพาะ Administrator (Helpdesk/Manager ส่งลิงก์รีเซ็ตรหัสผ่านได้อย่างเดียว)
        $this->authorizeAdministratorOnly();
        if ($normal_user->role !== 'user') {
            abort(404);
        }

        if (! $normal_user->hasHistory()) {
            $normal_user->delete();

            return redirect()->route('normal_users.index')->with('success', 'ลบบัญชีผู้ใช้งานถาวรเรียบร้อยแล้ว (เนื่องจากเป็นบัญชีที่ไม่มีประวัติการใช้งาน)');
        }

        $normal_user->update(['is_active' => false]);
        request()->attributes->set('audit_action', 'DEACTIVATE');
        request()->attributes->set('audit_note', 'เปลี่ยนสถานะเป็น Inactive แทนการลบถาวร เนื่องจากมีประวัติเชื่อมโยงกับใบงาน');

        return redirect()->route('normal_users.index')->with('success', 'ระงับบัญชีผู้ใช้งานเรียบร้อยแล้ว (ไม่สามารถลบถาวรได้เนื่องจากมีประวัติเชื่อมโยงกับใบงาน)');
    }

    public function import(Request $request): RedirectResponse
    {
        $this->authorizeAdministratorOnly();
        $request->validate([
            'csv_file' => ['required', 'file', 'max:2048', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! in_array(strtolower($value->getClientOriginalExtension()), ['csv', 'txt'], true)) {
                    $fail('กรุณาเลือกไฟล์นามสกุล .csv เท่านั้น');
                }
            }],
        ], [
            'csv_file.required' => 'กรุณาเลือกไฟล์ CSV',
            'csv_file.max' => 'ไฟล์ต้องมีขนาดไม่เกิน 2MB',
        ]);

        $rows = $this->readCsvRows($request->file('csv_file'));

        // จับคู่ชื่อบริษัทแบบไม่สนตัวพิมพ์เล็ก/ใหญ่ และรองรับชื่อย่อ
        $companies = Company::all(['name', 'short_name']);
        $companyLookup = [];
        foreach ($companies as $companyModel) {
            $companyLookup[mb_strtolower($companyModel->name)] = $companyModel->name;
            if (! empty($companyModel->short_name)) {
                $companyLookup[mb_strtolower($companyModel->short_name)] = $companyModel->name;
            }
        }

        $createdCount = 0;
        $updatedCount = 0;
        $errors = [];

        foreach ($rows as $index => $data) {
            $lineNumber = $index + 2; // +1 หัวตาราง, +1 เริ่มนับจาก 1
            $name = $data[0] ?? '';
            $email = strtolower($data[1] ?? '');
            $companyInput = $data[2] ?? '';
            $department = ($data[3] ?? '') ?: null;
            $phone = ($data[4] ?? '') ?: null;

            if ($name === '' || $email === '') {
                $errors[] = "แถว {$lineNumber}: ไม่มีชื่อหรืออีเมล";

                continue;
            }

            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors[] = "แถว {$lineNumber}: อีเมลไม่ถูกต้อง ({$email})";

                continue;
            }

            $companyName = $companyLookup[mb_strtolower($companyInput)] ?? null;
            if ($companyName === null) {
                $errors[] = "แถว {$lineNumber}: ไม่พบบริษัท \"{$companyInput}\" ในระบบ";

                continue;
            }

            $existingUser = User::where('email', $email)->first();

            if ($existingUser) {
                if ($existingUser->role !== 'user') {
                    $errors[] = "แถว {$lineNumber}: อีเมล {$email} เป็นบัญชีเจ้าหน้าที่ ไม่สามารถนำเข้าทับได้";

                    continue;
                }

                $existingUser->update([
                    'name' => $name,
                    'company' => $companyName,
                    'department' => $department,
                    'phone' => $phone,
                ]);
                $updatedCount++;

                continue;
            }

            User::create([
                'name' => $name,
                'email' => $email,
                'company' => $companyName,
                'department' => $department,
                'phone' => $phone,
                'role' => 'user',
                'password' => Hash::make('password123'),
                'email_verified_at' => now(),
            ]);
            $createdCount++;
        }

        $message = "นำเข้าข้อมูลสำเร็จ: เพิ่มใหม่ {$createdCount} รายการ, อัปเดต {$updatedCount} รายการ";
        if ($createdCount > 0) {
            $message .= ' (รหัสผ่านเริ่มต้นของบัญชีใหม่คือ password123)';
        }

        $redirect = redirect()->route('normal_users.index')->with('success', $message);

        if (! empty($errors)) {
            $redirect->with('import_errors', $errors);
        }

        return $redirect;
    }

    public function forceResetPassword(User $normal_user)
    {
        $this->authorizeNormalUserManagers();
        if ($normal_user->role !== 'user') {
            abort(404);
        }

        $status = PasswordBroker::broker()->sendResetLink(
            ['email' => $normal_user->email]
        );

        if ($status === PasswordBroker::RESET_LINK_SENT) {
            return back()->with('success', 'ส่งลิงก์ตั้งรหัสผ่านใหม่ไปยังอีเมล '.$normal_user->email.' สำเร็จแล้ว');
        }

        return back()->with('error', 'ไม่สามารถส่งลิงก์ตั้งรหัสผ่านใหม่ได้ โปรดลองอีกครั้ง');
    }

    private const ROLE_LABELS = [
        'helpdesk' => 'Helpdesk (Tier 1)',
        'technician' => 'ช่างเทคนิค (Tier 2)',
        'manager' => 'หัวหน้างาน (Tier 3)',
        'administrator' => 'ผู้ดูแลระบบ',
    ];

    /**
     * บทบาทที่ผู้ใช้งานปัจจุบันเลื่อนขั้นให้ได้ (Manager ห้ามมอบ manager/administrator)
     *
     * @return array<int, string>
     */
    private function promotableRoles(User $actor): array
    {
        return $actor->isAdministrator()
            ? ['helpdesk', 'technician', 'manager', 'administrator']
            : ['helpdesk', 'technician'];
    }

    /**
     * ทีมที่เลือกได้ตอนเลื่อนเป็นช่าง: Administrator เลือกได้ทุกทีม, Manager เฉพาะทีมที่ตนกำกับดูแล
     */
    private function promotableTeams(User $actor): Collection
    {
        $query = Team::where('is_active', true)->orderBy('name');

        if (! $actor->isAdministrator()) {
            $query->where('manager_id', $actor->id);
        }

        return $query->get(['id', 'name']);
    }

    public function promote(Request $request, User $normal_user): RedirectResponse
    {
        $actor = $request->user();
        if (! $actor || (! $actor->isAdministrator() && ! $actor->isManager())) {
            abort(403, 'เฉพาะผู้ดูแลระบบและหัวหน้างานเท่านั้นที่เลื่อนขั้นผู้ใช้งานได้');
        }

        if ($normal_user->role !== 'user') {
            abort(404);
        }

        $validated = $request->validate([
            'role' => ['required', 'string', Rule::in($this->promotableRoles($actor))],
            'team_id' => ['required_if:role,technician', 'nullable', 'integer', Rule::in($this->promotableTeams($actor)->pluck('id')->all())],
        ], [
            'role.in' => 'คุณไม่มีสิทธิ์เลื่อนขั้นเป็นบทบาทนี้',
            'team_id.required_if' => 'กรุณาเลือกทีมที่สังกัดสำหรับช่างเทคนิค',
            'team_id.in' => 'เลือกได้เฉพาะทีมที่คุณกำกับดูแล',
        ]);

        if (! $normal_user->is_active || $normal_user->email_verified_at === null) {
            return back()->with('error', 'เลื่อนขั้นได้เฉพาะบัญชีที่เปิดใช้งานและยืนยันอีเมลแล้วเท่านั้น');
        }

        // Separation of Duties: ห้ามเลื่อนขั้นหากผู้ใช้มีใบงานที่ตนเองแจ้งซ่อมค้างอยู่
        $hasOpenTickets = HelpdeskCase::where(function ($q) use ($normal_user) {
            $q->where('user_id', $normal_user->id)->orWhere('requester_email', $normal_user->email);
        })->whereNotIn('status', ['closed', 'cancelled'])->exists();

        if ($hasOpenTickets) {
            return back()->with('error', 'ไม่สามารถเลื่อนขั้นได้ เนื่องจากผู้ใช้นี้มีใบงานที่แจ้งซ่อมค้างอยู่ กรุณารอให้ใบงานปิดหรือยกเลิกก่อน');
        }

        $team = $validated['role'] === 'technician' ? Team::find($validated['team_id']) : null;

        DB::transaction(function () use ($normal_user, $validated, $team, $actor): void {
            $normal_user->update(['role' => $validated['role']]);

            if ($team) {
                $team->members()->syncWithoutDetaching([$normal_user->id => ['role_in_team' => 'member']]);
            }

            AuditLog::create([
                'user_id' => session('impersonated_by') ?: $actor->id,
                'action' => 'PROMOTE',
                'target_type' => 'normal_users.promote',
                'target_id' => $normal_user->id,
                'changes' => [
                    'role' => $validated['role'],
                    'team' => $team?->name,
                    'action_note' => 'เลื่อนขั้นผู้ใช้ทั่วไปเป็นทีมงาน IT',
                ],
                'old_values' => ['role' => 'user'],
            ]);
        });

        $normal_user->notify(new PromotedToItStaffNotification(self::ROLE_LABELS[$validated['role']], $team?->name));

        return back()->with('success', 'เลื่อนขั้น '.$normal_user->name.' เป็น '.self::ROLE_LABELS[$validated['role']].' เรียบร้อยแล้ว');
    }

    public function export(Request $request)
    {
        $this->authorizeAdministratorOnly();

        $query = User::where('role', 'user');

        if ($request->has('search') && ! empty($request->search)) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        if ($request->has('status_filter') && $request->status_filter !== '') {
            $query->where('is_active', $request->status_filter);
        }

        $users = $query->orderBy('company')->orderBy('department')->orderBy('name')->get();

        $headers = [
            'Content-type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename=normal_users_'.date('Ymd_His').'.csv',
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ];

        $callback = function () use ($users) {
            $file = fopen('php://output', 'w');
            fwrite($file, "\xEF\xBB\xBF"); // BOM for Excel UTF-8
            fputcsv($file, ['ชื่อ', 'อีเมล', 'บริษัท', 'แผนก', 'เบอร์โทรศัพท์', 'สถานะ', 'วันที่สร้าง', 'ใช้งานล่าสุด']);

            foreach ($users as $user) {
                fputcsv($file, [
                    $user->name,
                    $user->email,
                    $user->company,
                    $user->department ?? '-',
                    $user->phone ?? '-',
                    ! $user->is_active ? 'Inactive' : (! $user->hasVerifiedEmail() ? 'รอการยืนยันอีเมล' : 'Active'),
                    $user->created_at ? $user->created_at->format('Y-m-d H:i:s') : '-',
                    $user->last_login_at ? $user->last_login_at->format('Y-m-d H:i:s') : 'ไม่เคยเข้าใช้งาน',
                ]);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }
}
