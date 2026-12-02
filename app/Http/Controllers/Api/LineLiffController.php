<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class LineLiffController extends Controller
{
    private const LINE_VERIFY_ID_TOKEN_URL = 'https://api.line.me/oauth2/v2.1/verify';

    public function showLoginForm(): View
    {
        return view('line.liff-login', [
            'liffId' => (string) config('services.line.liff_id'),
        ]);
    }

    public function linkAccount(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
            'id_token' => 'required|string',
        ]);

        // ยืนยันตัวตน LINE จาก ID Token ที่ LINE ออกให้ (ห้ามเชื่อ userId ที่ส่งมาจากหน้าเว็บโดยตรง)
        $lineUserId = $this->verifyLineIdToken((string) $request->id_token);
        if ($lineUserId === null) {
            return response()->json([
                'success' => false,
                'message' => 'ไม่สามารถยืนยันตัวตนจาก LINE ได้ กรุณาปิดหน้าต่างแล้วเปิดลิงก์ผูกบัญชีใหม่อีกครั้ง',
            ], 422);
        }

        $user = User::where('email', $request->email)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'อีเมลหรือรหัสผ่านไม่ถูกต้อง',
            ], 401);
        }

        if ($user->isSuspended()) {
            return response()->json([
                'success' => false,
                'message' => 'บัญชีนี้ถูกระงับการใช้งาน กรุณาติดต่อผู้ดูแลระบบ',
            ], 403);
        }

        // บัญชี LINE หนึ่งบัญชีผูกได้กับผู้ใช้เพียงคนเดียว: ย้ายการผูกจากบัญชีเดิม (ถ้ามี) มายังบัญชีนี้
        DB::transaction(function () use ($user, $lineUserId): void {
            User::where('line_user_id', $lineUserId)
                ->where('id', '!=', $user->id)
                ->update(['line_user_id' => null]);

            $user->line_user_id = $lineUserId;
            $user->save();
        });

        return response()->json([
            'success' => true,
            'message' => 'ผูกบัญชีสำเร็จ!',
        ]);
    }

    /**
     * ตรวจสอบ LIFF ID Token กับ LINE แล้วคืนค่า LINE userId (sub) หรือ null หากไม่ผ่าน
     */
    private function verifyLineIdToken(string $idToken): ?string
    {
        $channelId = (string) config('services.line.login_channel_id');
        if ($channelId === '') {
            Log::warning('LINE link-account: ยังไม่ได้ตั้งค่า LINE_LOGIN_CHANNEL_ID จึงปฏิเสธการผูกบัญชี');

            return null;
        }

        try {
            $response = Http::asForm()
                ->timeout(10)
                ->post(self::LINE_VERIFY_ID_TOKEN_URL, [
                    'id_token' => $idToken,
                    'client_id' => $channelId,
                ]);
        } catch (\Throwable $e) {
            Log::warning('LINE link-account: เรียก API ตรวจสอบ ID Token ไม่สำเร็จ: '.$e->getMessage());

            return null;
        }

        $sub = $response->json('sub');

        return $response->successful() && is_string($sub) && $sub !== '' ? $sub : null;
    }
}
