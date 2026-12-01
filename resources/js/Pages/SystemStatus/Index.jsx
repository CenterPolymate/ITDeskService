import React, { useState } from 'react';
import { Head, router } from '@inertiajs/react';

const STATUS_STYLES = {
    ok: {
        label: 'ปกติ',
        icon: '✓',
        badge: 'bg-emerald-50 text-emerald-700 border-emerald-200',
    },
    warning: {
        label: 'ควรตรวจ',
        icon: '!',
        badge: 'bg-amber-50 text-amber-700 border-amber-200',
    },
    error: {
        label: 'ผิดปกติ',
        icon: '✕',
        badge: 'bg-red-50 text-red-700 border-red-200',
    },
    info: {
        label: 'ข้อมูล',
        icon: 'i',
        badge: 'bg-slate-50 text-slate-500 border-slate-200',
    },
};

function StatusBadge({ status }) {
    const style = STATUS_STYLES[status] ?? STATUS_STYLES.info;

    return (
        <span
            className={`inline-flex items-center gap-1 shrink-0 whitespace-nowrap rounded-full border px-2 py-0.5 text-xs font-medium ${style.badge}`}
        >
            <span
                aria-hidden="true"
                className="inline-flex h-3.5 w-3.5 items-center justify-center rounded-full border border-current text-[9px] leading-none"
            >
                {style.icon}
            </span>
            {style.label}
        </span>
    );
}

function SectionCard({ section }) {
    return (
        <section className="bg-white rounded-lg border border-slate-200 shadow-sm overflow-hidden">
            <header className="flex items-center justify-between gap-3 px-4 py-3 border-b border-slate-100">
                <h3 className="font-semibold text-slate-800">{section.title}</h3>
                <StatusBadge status={section.status} />
            </header>
            <ul className="divide-y divide-slate-100">
                {section.rows.map((row) => (
                    <li key={row.label} className="flex flex-col gap-1 px-4 py-2.5 sm:flex-row sm:items-center sm:justify-between sm:gap-4">
                        <div className="min-w-0 flex-1">
                            <p className="text-sm text-slate-700 leading-normal">{row.label}</p>
                            {row.hint && <p className="text-xs text-slate-400 leading-normal">{row.hint}</p>}
                        </div>
                        <div className="flex items-center gap-2 sm:shrink-0 sm:max-w-[55%] sm:justify-end sm:text-right">
                            <span className="font-mono text-sm text-slate-800 leading-normal break-words [overflow-wrap:anywhere]">{row.value}</span>
                            <StatusBadge status={row.status} />
                        </div>
                    </li>
                ))}
            </ul>
        </section>
    );
}

export default function Index({ report }) {
    const [isRefreshing, setIsRefreshing] = useState(false);
    const hasErrors = report.issues.some((issue) => issue.status === 'error');

    const handleRefresh = () => {
        router.reload({
            only: ['report'],
            onStart: () => setIsRefreshing(true),
            onFinish: () => setIsRefreshing(false),
        });
    };

    return (
        <>
            <Head title="สถานะระบบ (System Status)" />

            <div className="py-6 sm:py-8 bg-gray-50 min-h-screen">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
                    {/* Header & Summary */}
                    <section className="bg-white rounded-lg border border-slate-200 shadow-sm p-4 space-y-3">
                        <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                            <div>
                                <h2 className="font-semibold text-xl text-slate-800 leading-tight">สถานะระบบ</h2>
                                <p className="text-xs text-slate-500 mt-1 leading-normal">
                                    ตรวจจากเซิร์ฟเวอร์ที่เปิดอยู่ตอนนี้ · อ่านอย่างเดียว ไม่แก้ไขอะไร · ตรวจล่าสุด {report.checked_at}
                                </p>
                            </div>
                            <div className="flex items-center gap-2">
                                <StatusBadge status={report.overall} />
                                <button
                                    type="button"
                                    onClick={handleRefresh}
                                    disabled={isRefreshing}
                                    className="inline-flex items-center gap-1.5 whitespace-nowrap rounded-full border border-slate-300 bg-white px-3 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-60 transition"
                                >
                                    <svg
                                        className={`w-3.5 h-3.5 ${isRefreshing ? 'animate-spin' : ''}`}
                                        fill="none"
                                        stroke="currentColor"
                                        viewBox="0 0 24 24"
                                    >
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                                    </svg>
                                    {isRefreshing ? 'กำลังตรวจ...' : 'ตรวจใหม่'}
                                </button>
                            </div>
                        </div>

                        {report.issues.length === 0 ? (
                            <div className="rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-700">
                                ทุกข้อปกติ ไม่มีเรื่องที่ต้องแก้
                            </div>
                        ) : (
                            <div
                                className={`rounded-md border px-3 py-2 text-sm ${
                                    hasErrors ? 'border-red-200 bg-red-50 text-red-800' : 'border-amber-200 bg-amber-50 text-amber-800'
                                }`}
                            >
                                <p className="font-medium">พบ {report.issues.length} เรื่องที่ควรแก้</p>
                                <ul className="mt-1.5 space-y-1">
                                    {report.issues.map((issue) => (
                                        <li key={`${issue.section}-${issue.label}`} className="flex items-start gap-2 leading-normal">
                                            <StatusBadge status={issue.status} />
                                            <span>
                                                <span className="font-medium">{issue.section} · {issue.label}:</span> {issue.value}
                                                {issue.hint && <span className="opacity-80"> — {issue.hint}</span>}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}
                    </section>

                    {/* Section Cards */}
                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-4 items-start">
                        {report.sections.map((section) => (
                            <SectionCard key={section.key} section={section} />
                        ))}
                    </div>
                </div>
            </div>
        </>
    );
}
