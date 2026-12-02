<?php

use App\Http\Middleware\CheckRole;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LogAdminActions;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // CloudPanel: Nginx (443/HTTPS) → Varnish → Nginx → PHP-FPM ทำงานบนเครื่องเดียวกัน
        // เชื่อเฉพาะ Proxy ภายในเครื่อง (loopback) เพื่อให้ Laravel รู้ว่าผู้ใช้เข้ามาทาง https และเห็น IP จริงของผู้ใช้
        // ไม่เชื่อ X-Forwarded-Host เพื่อป้องกันการปลอมโดเมนในลิงก์รีเซ็ตรหัสผ่าน (Host Header Injection)
        $middleware->trustProxies(
            at: ['127.0.0.1', '::1'],
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );

        $middleware->web(append: [
            EnsureUserIsActive::class,
            HandleInertiaRequests::class,
            LogAdminActions::class,
        ]);
        $middleware->alias([
            'role' => CheckRole::class,
        ]);
        $middleware->validateCsrfTokens(except: [
            '/api/line/webhook',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
