# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

**ภาษาในการสื่อสาร: ตอบและพูดคุยกับผู้ใช้เป็นภาษาไทยเสมอ** (โค้ด คำสั่ง และศัพท์เทคนิคใช้ตามต้นฉบับได้)

**`AGENTS.md` is the authoritative rulebook** (Thai) for coding standards, business rules and the "อัพเดทเอกสาร" (update docs) workflow — read it before changing behaviour. Business context lives in `CONTEXT.md`, `docs/system_architecture.md`, `docs/er_diagram.md`, `docs/glossary.md`. Keep user-facing text and docs in Thai.

## Commands

```bash
composer dev                      # php artisan dev (server + vite etc.)
npm run dev / npm run build       # Vite; run build after JS/CSS/Blade changes if UI doesn't update
php artisan test                  # full suite (PHPUnit 12, sqlite :memory:)
php artisan test --filter=TicketManagementTest            # one class
php artisan test --filter=test_method_name                # one method
php artisan make:test --phpunit --no-interaction FooTest  # new Feature test
vendor/bin/pint                   # REQUIRED after editing any PHP file
php artisan migrate --seed        # seed accounts: admin@/manager@/helpdesk@example.com, password "password"
php artisan sla:check-warnings    # SLA warning/breach notifier (scheduled every minute)
composer test                     # clears config cache then runs php artisan test
php artisan audit:purge           # purge old audit logs (scheduled daily); other commands: ClearTickets, MakeAttachmentsPrivate
```

Always pass `--no-interaction` to Artisan. Don't use Tinker as a substitute for tests. The `laravel-boost` MCP server (schema, DB query, docs search, logs) is configured in `.mcp.json`.

## Architecture

**Stack:** Laravel 13 (PHP 8.3, `bootstrap/app.php` style config), Inertia v3 + React 19 pages in `resources/js/Pages/`, Tailwind, MySQL in prod. Breeze-derived auth.

**Hybrid shell — one navbar:** `resources/views/app.blade.php` is the Inertia root and `@include`s the single Blade navbar `resources/views/layouts/navigation.blade.php` (Alpine.js via `resources/js/app.js`). React pages must NOT render their own nav/layout (`GuestLayout.jsx` is only for guest pages). The P-CAR Form 4 print page is pure Blade (`resources/views/tickets/print.blade.php`, legal-size, pixel-perfect). Redirects crossing Inertia↔Blade (print, impersonation) must use `Inertia::location()`.

**Authorization is inline in controllers**, not via route middleware: routes in `routes/web.php` are just `auth` + `verified`; each controller checks `$user->role` / `User::isAdministrator()`, `isManager()`, `isHelpdesk()`, `isTechnician()`, `managedTeams()`, `teams()` and aborts 403 or redirects. A `role` middleware alias (`CheckRole`) exists but is largely unused. Five roles: `user`, `helpdesk` (Tier 1), `technician` (Tier 2, teams via `team_user`), `manager` (Tier 3, `teams.manager_id`), `administrator`. Only `user` may create tickets.

**Ticket model = `App\Models\HelpdeskCase`** (table `helpdesk_cases`), id format `IT-YYYYMM-XXXX`. Its `scopeFilter()` holds all dashboard filter logic (status buckets, `tier2_tab`, `manager_tab`, technician, team…); accessors provide `status_label`, `task2_status_label`, `is_overdue`, etc. Teams on tickets are referenced by name in `escalated_to_team` (hence cascade-on-rename in `TeamController@update`).

**Workflow state machine** lives in `TicketController::updateStatus`, dispatched on a request `action` field (`start_analyzing`, `update_analysis`, `save_notes`, `resolve`, `update_notes`, `accept_resolution`, `cancel`, `close`, `start_preventive_measure`, `preventive_action`, `close_preventive_measure`). Triage/escalation is `TicketController::assign`. Status flow: `pending → assigned → analyzing → in_progress → resolved → closed` (or `cancelled`). After close, the manager decides on Task 2 / P-CAR via `preventive_measure` (`pending_review`, `in_progress`, `done`, `cancelled`); `done` locks it.

**SLA:** `App\Services\SlaService::calculateDueDate()` supports 24x7 and 8x5 business-hours (Mon–Fri 08–12, 13–17, skips `holidays`). `CheckSlaWarnings` command sends `SlaAlertNotification` once per stage, guarded by `sla_warning_sent_at` / `sla_breached_sent_at`. Scheduler in `routes/console.php` — every time-based entry must have `->timezone('Asia/Bangkok')`.

**Cross-cutting middleware** (appended to `web` in `bootstrap/app.php`): `HandleInertiaRequests` shares auth + cached `branding` (`Setting::getBranding()`, 24h cache); `LogAdminActions` writes `AuditLog` rows for admin mutations, storing only changed fields for settings (`target_id = null`).

**Scheduler** (`routes/console.php`) also runs daily `audit:purge` and spatie `backup:run`/`backup:clean`, plus a heartbeat written to cache (`scheduler_last_heartbeat`) used by `SystemStatusService` for health display.

**Standalone CSS:** the P-CAR print page and LIFF page use `standalone.css`, built by Vite from `tailwind.standalone.config.js` (not the CDN) — rebuild with `npm run build` after changing their classes.

**Settings** are DB-backed (`Setting` model); SMTP values from DB override mail config in `AppServiceProvider`. **LINE OA:** `Api/LineWebhookController` (CSRF-exempt `/api/line/webhook`) and `Api/LineLiffController` for account linking. **CSV import** goes through `Controller::readCsvRows()` (handles BOM, CP874, `;`/tab delimiters). **Backups** via spatie/laravel-backup (`BackupController`, manual runs use `--disable-notifications`).

**Frontend shared pieces:** reuse `Components/SortableHeader.jsx` (sortable tables; backend must whitelist sort columns and tie-break `id desc`), `Components/TicketContextMeta.jsx` (requester/location cell), `Utils/webNotification.js` (Web Audio tones). Dates display as `d F Y` in Thai locale, Asia/Bangkok.

## Conventions worth remembering
- PHP: constructor property promotion, explicit param/return types, braces on every control structure.
- Tailwind: for single-side accent borders use directional colors (`border-t-4 border-t-emerald-500 border-x border-b border-slate-200`) to avoid VS Code `cssConflict` warnings; tables left-aligned with action column `text-right`; selects need `pr-8`/`pr-9`.
- Deploy target is CloudPanel via `git pull` on the server (see `docs/deployment_guide.md`).
