<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Team;
use App\Models\User;
use App\Notifications\DemotedFromItStaffNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class UserManagementController extends Controller
{
    /**
     * บทบาทที่ Manager (Tier 3) เลื่อนขั้น/ลดบทบาทให้ได้ (ห้ามมอบ manager หรือ administrator)
     */
    private const MANAGER_ASSIGNABLE_ROLES = ['user', 'helpdesk', 'technician', 'team_hardware', 'team_network', 'team_software'];

    private function authorizeAdminOrManager(): void
    {
        $user = request()->user();
        if (! $user || ! in_array($user->role, ['administrator', 'manager', 'manager_software', 'manager_network_hardware'], true)) {
            abort(403, 'Unauthorized action.');
        }
    }

    private function authorizeAdministratorOnly(): void
    {
        if (! request()->user()?->isAdministrator()) {
            abort(403, 'Unauthorized action. Only administrators can perform this action.');
        }
    }

    /**
     * Manager จัดการได้เฉพาะบัญชี Helpdesk/ช่าง (ห้ามแตะบัญชี Administrator หรือ Manager ด้วยกัน)
     */
    private function authorizeManageableTarget(User $target): void
    {
        $actor = request()->user();
        if ($actor->isAdministrator()) {
            return;
        }

        if ($target->isAdministrator() || $target->isManager()) {
            abort(403, 'Manager ไม่มีสิทธิ์จัดการบัญชีผู้ดูแลระบบหรือหัวหน้างาน');
        }
    }

    public function index(Request $request): Response
    {
        $this->authorizeAdminOrManager();

        $query = User::where('role', '!=', 'user');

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

        $allowedSorts = ['name', 'email', 'role', 'company', 'department', 'is_active', 'created_at'];
        if (! in_array($sort, $allowedSorts)) {
            $sort = 'created_at';
        }
        if (! in_array($direction, ['asc', 'desc'])) {
            $direction = 'desc';
        }

        $users = $query->orderBy($sort, $direction)->paginate(10)->appends($request->query());

        $baseUsers = User::where('role', '!=', 'user');
        $availableStatuses = [
            '1' => (clone $baseUsers)->where('is_active', true)->whereNotNull('email_verified_at')->exists(),
            'unverified' => (clone $baseUsers)->where('is_active', true)->whereNull('email_verified_at')->exists(),
            '0' => (clone $baseUsers)->where('is_active', false)->exists(),
        ];

        return Inertia::render('Users/Index', [
            'users' => $users,
            'available_statuses' => $availableStatuses,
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

        return Inertia::render('Users/Create', [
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
            'role' => ['required', 'string', 'in:helpdesk,technician,team_hardware,team_network,team_software,manager,manager_software,manager_network_hardware,administrator'],
            'company' => ['required', 'string', 'exists:companies,name'],
            'department' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:20'],
        ]);

        if ($request->role === 'administrator' && request()->user()->role !== 'administrator') {
            abort(403, 'Unauthorized action: only administrators can grant administrator role.');
        }

        User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'role' => $request->role,
            'company' => $request->company,
            'department' => $request->department,
            'phone' => $request->phone,
            'email_verified_at' => now(),
        ]);

        return redirect()->route('users.index')->with('success', 'สร้างบัญชีผู้ใช้งาน IT เรียบร้อยแล้ว');
    }

    public function edit(User $user): Response
    {
        $this->authorizeAdminOrManager();
        $this->authorizeManageableTarget($user);
        $companies = Company::with('departments')->where('is_active', true)->orderBy('name')->get();

        return Inertia::render('Users/Edit', [
            'user' => $user,
            'companies' => $companies,
        ]);
    }

    public function update(Request $request, User $user)
    {
        $this->authorizeAdminOrManager();
        $this->authorizeManageableTarget($user);

        // Manager (Tier 3): เลื่อนขั้น/ลดบทบาทได้อย่างเดียว ห้ามแก้อีเมล รหัสผ่าน หรือสถานะบัญชี
        if (! $request->user()->isAdministrator()) {
            $request->validate([
                'role' => ['required', 'string', Rule::in(self::MANAGER_ASSIGNABLE_ROLES)],
            ], [
                'role.in' => 'Manager เลื่อนขั้นหรือลดบทบาทได้เฉพาะ ผู้ใช้ทั่วไป, Helpdesk หรือช่างเฉพาะทาง เท่านั้น',
            ]);

            // จำกัดเฉพาะพนักงานที่สังกัดทีมซึ่ง Manager คนนี้กำกับดูแล (managedTeams)
            $managedTeamIds = $request->user()->managedTeams()->pluck('id');
            if (! $user->teams()->whereIn('teams.id', $managedTeamIds)->exists()) {
                abort(403, 'Manager ปรับบทบาทได้เฉพาะพนักงานในทีมที่ตนกำกับดูแลเท่านั้น');
            }

            $user->update(['role' => $request->role]);

            // ลดเป็นผู้ใช้ทั่วไป: ปลดออกจากทีมทั้งหมดอัตโนมัติ
            if ($request->role === 'user') {
                $user->teams()->detach();
            }

            return redirect()->route('users.index')->with('success', 'ปรับบทบาทผู้ใช้งานเรียบร้อยแล้ว');
        }

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'role' => ['required', 'string', 'in:helpdesk,technician,team_hardware,team_network,team_software,manager,manager_software,manager_network_hardware,administrator,user'],
            'company' => ['required', 'string', 'exists:companies,name'],
            'department' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:20'],
        ];

        if ($request->filled('password')) {
            $rules['password'] = ['required', 'confirmed', Password::defaults()];
        }

        $request->validate($rules);

        if ($request->role === 'administrator' && request()->user()->role !== 'administrator') {
            abort(403, 'Unauthorized action: only administrators can grant administrator role.');
        }

        $updateData = [
            'email' => $request->email,
            'role' => $request->role,
            'company' => $request->company,
            'department' => $request->department,
            'phone' => $request->phone,
            'is_active' => $request->has('is_active'),
        ];

        // Only allow name update if not administrator
        if ($user->role !== 'administrator') {
            $updateData['name'] = $request->name;
        }

        if ($request->filled('password')) {
            $updateData['password'] = Hash::make($request->password);
        }

        $user->update($updateData);

        return redirect()->route('users.index')->with('success', 'อัปเดตข้อมูลผู้ใช้งานเรียบร้อยแล้ว');
    }

    /**
     * ลดบทบาททีมงาน IT กลับเป็นผู้ใช้ทั่วไป: ปลดออกจากทีมทั้งหมด ส่งอีเมลแจ้ง และบันทึก AuditLog (DEMOTE)
     */
    public function demote(Request $request, User $user): RedirectResponse
    {
        $this->authorizeAdminOrManager();
        $this->authorizeManageableTarget($user);

        $actor = $request->user();

        if ($user->role === 'user') {
            abort(404);
        }

        if ($user->id === $actor->id) {
            return back()->with('error', 'ไม่สามารถลดบทบาทของตัวเองได้');
        }

        if (! $actor->isAdministrator()) {
            // Manager ลดบทบาทได้เฉพาะ Helpdesk/ช่างที่สังกัดทีมซึ่งตนกำกับดูแล
            $managedTeamIds = $actor->managedTeams()->pluck('id');
            if (! $user->teams()->whereIn('teams.id', $managedTeamIds)->exists()) {
                abort(403, 'Manager ลดบทบาทได้เฉพาะพนักงานในทีมที่ตนกำกับดูแลเท่านั้น');
            }
        }

        $oldRole = $user->role;
        $teamNames = $user->teams()->pluck('teams.name')->all();

        DB::transaction(function () use ($user, $actor, $oldRole, $teamNames): void {
            $user->update(['role' => 'user']);
            $user->teams()->detach();
            Team::where('manager_id', $user->id)->update(['manager_id' => null]);

            AuditLog::create([
                'user_id' => session('impersonated_by') ?: $actor->id,
                'action' => 'DEMOTE',
                'target_type' => 'users.demote',
                'target_id' => $user->id,
                'changes' => [
                    'role' => 'user',
                    'teams_removed' => $teamNames,
                    'action_note' => 'ลดบทบาททีมงาน IT กลับเป็นผู้ใช้ทั่วไป',
                ],
                'old_values' => ['role' => $oldRole],
            ]);
        });

        $user->notify(new DemotedFromItStaffNotification);

        return redirect()->route('users.index')->with('success', 'ลดบทบาท '.$user->name.' เป็นผู้ใช้ทั่วไปเรียบร้อยแล้ว');
    }

    public function destroy(User $user)
    {
        $this->authorizeAdministratorOnly();

        if ($user->id === request()->user()->id) {
            return redirect()->route('users.index')->with('error', 'ไม่สามารถระงับบัญชีของตัวเองได้');
        }

        if (! $user->hasHistory()) {
            $user->delete();

            return redirect()->route('users.index')->with('success', 'ลบบัญชีผู้ใช้งานถาวรเรียบร้อยแล้ว (เนื่องจากเป็นบัญชีที่ไม่มีประวัติการใช้งาน)');
        }

        $user->update(['is_active' => false]);
        request()->attributes->set('audit_action', 'DEACTIVATE');
        request()->attributes->set('audit_note', 'เปลี่ยนสถานะเป็น Inactive แทนการลบถาวร เนื่องจากมีประวัติเชื่อมโยงกับใบงาน');

        return redirect()->route('users.index')->with('success', 'ระงับบัญชีผู้ใช้งานเรียบร้อยแล้ว (ไม่สามารถลบถาวรได้เนื่องจากมีประวัติเชื่อมโยงกับใบงาน)');
    }

    public function forceResetPassword(User $user)
    {
        $this->authorizeAdminOrManager();
        $this->authorizeManageableTarget($user);

        $status = PasswordBroker::broker()->sendResetLink(
            ['email' => $user->email]
        );

        if ($status === PasswordBroker::RESET_LINK_SENT) {
            return back()->with('success', 'ส่งลิงก์ตั้งรหัสผ่านใหม่ไปยังอีเมล '.$user->email.' สำเร็จแล้ว');
        }

        return back()->with('error', 'ไม่สามารถส่งลิงก์ตั้งรหัสผ่านใหม่ได้ โปรดลองอีกครั้ง');
    }

    public function export(Request $request)
    {
        $this->authorizeAdminOrManager();

        $query = User::where('role', '!=', 'user');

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

        $users = $query->orderBy('role')->orderBy('name')->get();

        $headers = [
            'Content-type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename=it_users_'.date('Ymd_His').'.csv',
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ];

        $callback = function () use ($users) {
            $file = fopen('php://output', 'w');
            fwrite($file, "\xEF\xBB\xBF"); // BOM for Excel UTF-8
            fputcsv($file, ['ชื่อ', 'อีเมล', 'ตำแหน่ง (Role)', 'บริษัท', 'แผนก', 'สถานะ', 'ใช้งานล่าสุด']);

            foreach ($users as $user) {
                fputcsv($file, [
                    $user->name,
                    $user->email,
                    $user->role,
                    $user->company,
                    $user->department ?? '-',
                    ! $user->is_active ? 'Inactive' : (! $user->hasVerifiedEmail() ? 'รอการยืนยันอีเมล' : 'Active'),
                    $user->last_login_at ? $user->last_login_at->format('Y-m-d H:i:s') : 'ไม่เคยเข้าใช้งาน',
                ]);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }
}
