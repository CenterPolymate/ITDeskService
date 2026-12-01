<?php

namespace App\Http\Controllers;

use App\Services\SystemStatusService;
use Inertia\Inertia;
use Inertia\Response;

class SystemStatusController extends Controller
{
    public function __construct(private readonly SystemStatusService $systemStatus) {}

    /**
     * หน้าสถานะระบบ (อ่านอย่างเดียว) สงวนสิทธิ์เฉพาะ Administrator
     */
    public function index(): Response
    {
        if (! request()->user()?->isAdministrator()) {
            abort(403, 'Unauthorized action.');
        }

        return Inertia::render('SystemStatus/Index', [
            'report' => $this->systemStatus->report(),
        ]);
    }
}
