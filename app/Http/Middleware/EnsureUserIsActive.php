<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * ตัด Session ของบัญชีที่ถูกระงับ (is_active = false) ออกทันที
 * แม้ผู้ใช้จะล็อกอินค้างไว้ก่อนถูกระงับ หรือใช้ Remember Me cookie
 * (ยกเว้นระหว่างที่ Administrator ใช้งานโหมด Impersonation)
 */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->isSuspended() && ! $request->session()->has('impersonated_by')) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors([
                'login' => 'บัญชีนี้ถูกระงับการใช้งาน กรุณาติดต่อผู้ดูแลระบบ',
            ]);
        }

        return $next($request);
    }
}
