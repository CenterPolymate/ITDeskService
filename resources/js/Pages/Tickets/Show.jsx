import InputError from '@/Components/InputError';
import Modal from '@/Components/Modal';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import {
    sendBrowserNotification,
    markTicketAsViewed,
    dismissToastByTicketId,
} from '@/Utils/webNotification';

// Format Date to Thai standard
function formatThaiDateTime(dateStr) {
    if (!dateStr) return '-';
    try {
        const d = new Date(dateStr);
        return new Intl.DateTimeFormat('th-TH', {
            day: 'numeric',
            month: 'long',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
        }).format(d) + ' น.';
    } catch {
        return dateStr;
    }
}

function formatThaiDateOnly(dateStr) {
    if (!dateStr) return '-';
    try {
        const d = new Date(dateStr);
        return new Intl.DateTimeFormat('th-TH', {
            day: 'numeric',
            month: 'long',
            year: 'numeric',
        }).format(d);
    } catch {
        return dateStr;
    }
}

export default function Show({ ticket, categories = [], teams = [] }) {
    const user = usePage().props.auth.user;
    const flash = usePage().props.flash || {};

    const availableTeams = teams && teams.length > 0 ? teams : [
        { id: 1, code: 'HW', name: 'Hardware' },
        { id: 2, code: 'NET', name: 'Network' },
        { id: 3, code: 'SW', name: 'Software' },
    ];

    // Helper to intelligently resolve the team that handled Task 1
    const getTask1DefaultTeam = () => {
        if (!ticket) return '';

        // 1. Check ticket.escalated_to_team (exact name, code, case-insensitive, or legacy role)
        if (ticket.escalated_to_team) {
            const raw = String(ticket.escalated_to_team).trim();

            // Direct exact match by name
            const exactName = availableTeams.find((t) => t.name === raw);
            if (exactName) return exactName.name;

            // Direct exact match by code (e.g. 'HW' -> 'Hardware')
            const exactCode = availableTeams.find((t) => t.code === raw);
            if (exactCode) return exactCode.name;

            // Case-insensitive match by name or code
            const ciMatch = availableTeams.find(
                (t) => t.name.toLowerCase() === raw.toLowerCase() || t.code.toLowerCase() === raw.toLowerCase()
            );
            if (ciMatch) return ciMatch.name;

            // Legacy role mapping (e.g. 'team_hardware' -> 'Hardware')
            const legacyMap = {
                team_hardware: 'Hardware',
                team_network: 'Network',
                team_software: 'Software',
            };
            const mappedRole = legacyMap[raw.toLowerCase()];
            if (mappedRole) {
                const legacyMatch = availableTeams.find(
                    (t) => t.name.toLowerCase() === mappedRole.toLowerCase() || t.code.toLowerCase() === mappedRole.toLowerCase()
                );
                if (legacyMatch) return legacyMatch.name;
            }
        }

        // 2. Fallback: Find team from the technician who resolved, worked on, or analyzed Task 1
        const tech = ticket.resolved_by || ticket.in_progress_by || ticket.analyzing_by || ticket.assigned_by;
        if (tech) {
            // Check tech's teams relationship
            if (Array.isArray(tech.teams) && tech.teams.length > 0) {
                const teamMatch = availableTeams.find((t) =>
                    tech.teams.some((tt) => tt.id === t.id || tt.name === t.name || tt.code === t.code)
                );
                if (teamMatch) return teamMatch.name;
            }

            // Check tech's legacy role
            if (tech.role) {
                const legacyMap = {
                    team_hardware: 'Hardware',
                    team_network: 'Network',
                    team_software: 'Software',
                };
                const mappedRole = legacyMap[tech.role];
                if (mappedRole) {
                    const legacyMatch = availableTeams.find(
                        (t) => t.name.toLowerCase() === mappedRole.toLowerCase()
                    );
                    if (legacyMatch) return legacyMatch.name;
                }
            }
        }

        return '';
    };

    const defaultTask1Team = getTask1DefaultTeam();

    // Determine permissions
    const isRequester = user.email === ticket.requester_email;
    const isHelpdesk = user.role === 'helpdesk';
    const isManager = typeof user.role === 'string' && user.role.includes('manager');
    const isTier2 = (typeof user.role === 'string' && ['team_hardware', 'team_network', 'team_software', 'technician'].includes(user.role)) ||
        (Array.isArray(user.teams) && user.teams.length > 0);

    let isAssignedTeam = false;
    if (ticket.escalated_to_team) {
        if (user.role && user.role.startsWith('team_')) {
            const teamMap = { team_hardware: 'Hardware', team_network: 'Network', team_software: 'Software' };
            if (teamMap[user.role] === ticket.escalated_to_team) {
                isAssignedTeam = true;
            }
        }
        if (Array.isArray(user.teams) && user.teams.some(t => t.name === ticket.escalated_to_team || t.code === ticket.escalated_to_team)) {
            isAssignedTeam = true;
        }
    }
    if (!ticket.escalated_to_team && user.role === 'helpdesk') {
        isAssignedTeam = true;
    }

    const isTask2Active = Boolean(ticket.requires_preventive_measure) &&
        ['in_progress', 'pending_review'].includes(ticket.preventive_measure);

    const isRevertingOrCancellingTask2 = Boolean(
        ticket.requires_preventive_measure === true ||
        ticket.pcar_no ||
        ['assigned', 'in_progress', 'pending_review', 'done', 'cancelled'].includes(ticket.preventive_measure)
    );

    const canStartTask2 = isTier2 && (!ticket.escalated_to_team || isAssignedTeam);

    const canEditNotes = (
        isAssignedTeam ||
        user.role === 'helpdesk' ||
        user.role === 'administrator' ||
        isManager
    ) && (
        ['in_progress', 'resolved'].includes(ticket.status) ||
        (ticket.status === 'closed' && isTask2Active)
    );

    const canTriage = (isHelpdesk || isManager || user.role === 'administrator') && (
        ['pending', 'assigned'].includes(ticket.status) ||
        ((isManager || user.role === 'administrator') && !['resolved', 'approved', 'closed', 'cancelled'].includes(ticket.status)) ||
        (!ticket.escalated_to_team && !['resolved', 'approved', 'closed', 'cancelled'].includes(ticket.status))
    );

    const canCancel = (isRequester || isHelpdesk || isManager) &&
        ['pending', 'assigned', 'analyzing', 'in_progress'].includes(ticket.status);

    const prevCommentsCountRef = useRef(null);
    const prevStatusRef = useRef(null);

    // Live auto-polling for comments and ticket status every 15s
    useEffect(() => {
        const interval = setInterval(() => {
            router.reload({ only: ['ticket'], preserveScroll: true });
        }, 15000);
        return () => clearInterval(interval);
    }, []);

    // Mark ticket as viewed immediately and dismiss any active toast for it
    useEffect(() => {
        if (ticket?.id) {
            markTicketAsViewed(ticket.id, user?.id);
            dismissToastByTicketId(ticket.id);
        }
    }, [ticket?.id, user?.id]);

    // Watch for new incoming comments from other users and notify
    useEffect(() => {
        const comments = ticket.comments || [];
        if (prevCommentsCountRef.current === null) {
            prevCommentsCountRef.current = comments.length;
            prevStatusRef.current = ticket.status;
            return;
        }

        // Check new comments
        if (comments.length > prevCommentsCountRef.current) {
            const newComments = comments.slice(prevCommentsCountRef.current);
            const lastComment = newComments[newComments.length - 1];
            if (lastComment && lastComment.user_id !== user.id) {
                const senderName = user.role === 'user' && lastComment.user?.role !== 'user'
                    ? 'เจ้าหน้าที่ไอที (IT Support)'
                    : (lastComment.user?.name || 'มีผู้ใช้งาน');

                sendBrowserNotification(`💬 ข้อความใหม่จาก ${senderName} [${ticket.ticket_no}]`, {
                    body: lastComment.message || (lastComment.attachment_path ? '📎 ส่งไฟล์รูปภาพแนบ' : 'มีข้อความใหม่'),
                    tag: `comment-${lastComment.id}`,
                    ticket_no: ticket.ticket_no,
                    type: 'chat',
                    onClick: () => {
                        window.focus();
                        if (commentsContainerRef.current) {
                            commentsContainerRef.current.scrollTop = commentsContainerRef.current.scrollHeight;
                        }
                    },
                });
            }
        }
        prevCommentsCountRef.current = comments.length;

        // Check status change
        if (prevStatusRef.current && prevStatusRef.current !== ticket.status) {
            sendBrowserNotification(`📌 ใบงาน #${ticket.ticket_no} เปลี่ยนสถานะ`, {
                body: `สถานะปัจจุบัน: ${ticket.status_label || ticket.status}`,
                tag: `status-${ticket.id}-${ticket.status}`,
                ticket_no: ticket.ticket_no,
                type: ticket.status === 'resolved' ? 'resolved' : (ticket.priority === 'urgent' ? 'urgent' : 'info'),
                onClick: () => {
                    window.focus();
                },
            });
        }
        prevStatusRef.current = ticket.status;
    }, [ticket.comments, ticket.status]);

    // Scroll comments to bottom
    const commentsContainerRef = useRef(null);
    useEffect(() => {
        if (commentsContainerRef.current) {
            commentsContainerRef.current.scrollTop = commentsContainerRef.current.scrollHeight;
        }
    }, [ticket.comments]);

    // SLA Countdown
    const [timeLeft, setTimeLeft] = useState('--:--:--');
    const [isOverdue, setIsOverdue] = useState(false);
    const [isWarning, setIsWarning] = useState(false);

    useEffect(() => {
        if (!ticket.sla_due_at || ['resolved', 'approved', 'closed', 'cancelled'].includes(ticket.status)) return;

        const updateSla = () => {
            const dueTime = new Date(ticket.sla_due_at).getTime();
            const now = new Date().getTime();
            const distance = dueTime - now;

            const overdue = distance < 0;
            const warning = !overdue && distance <= 60 * 60 * 1000;
            setIsOverdue(overdue);
            setIsWarning(warning);

            const absDistance = Math.abs(distance);
            const days = Math.floor(absDistance / (1000 * 60 * 60 * 24));
            const hours = Math.floor((absDistance % (1000 * 60 * 60 * 24)) / (1000 * 60 * 60));
            const minutes = Math.floor((absDistance % (1000 * 60 * 60)) / (1000 * 60));
            const seconds = Math.floor((absDistance % (1000 * 60)) / 1000);

            let timeString = '';
            if (days > 0) timeString += `${days}d `;
            timeString += `${String(hours).padStart(2, '0')}:${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`;

            setTimeLeft((overdue ? '-' : '') + timeString);
        };

        updateSla();
        const interval = setInterval(updateSla, 1000);
        return () => clearInterval(interval);
    }, [ticket.sla_due_at, ticket.status]);

    // Acceptance 5-min timer for Helpdesk
    const [nowTime, setNowTime] = useState(Date.now());
    useEffect(() => {
        const interval = setInterval(() => setNowTime(Date.now()), 1000);
        return () => clearInterval(interval);
    }, []);

    const targetTimeMs = ticket.resolved_at ? new Date(ticket.resolved_at).getTime() + 5 * 60 * 1000 : 0;
    const timeLeftMs = Math.max(0, targetTimeMs - nowTime);
    const canAccept = isRequester || timeLeftMs === 0;
    const acceptTimerSeconds = Math.floor(timeLeftMs / 1000);
    const acceptTimerFormatted = `${String(Math.floor(acceptTimerSeconds / 60)).padStart(2, '0')}:${String(acceptTimerSeconds % 60).padStart(2, '0')}`;

    // Modals & Edit Mode states
    const [editNotesMode, setEditNotesMode] = useState(false);
    const [showCsatModal, setShowCsatModal] = useState(false);
    const [showHandoverModal, setShowHandoverModal] = useState(false);
    const [isSavingNotes, setIsSavingNotes] = useState(false);
    const [isStartingAnalyzing, setIsStartingAnalyzing] = useState(false);
    const [csatRating, setCsatRating] = useState(5);
    const [csatHover, setCsatHover] = useState(0);
    const [csatFeedback, setCsatFeedback] = useState('');
    const [showCancelModal, setShowCancelModal] = useState(false);
    const [cancelReason, setCancelReason] = useState('');
    const [previewImage, setPreviewImage] = useState(null);

    const defaultCategories = [
        { id: 'Hardware', name: 'อุปกรณ์ Hardware' },
        { id: 'Software', name: 'โปรแกรม Software' },
        { id: 'Network', name: 'ระบบ Network' },
    ];
    const rawCategories = categories && categories.length > 0 ? categories : defaultCategories;
    const filteredCategories = rawCategories.filter((cat) => {
        const n = (cat.name || '').trim().toLowerCase();
        return n !== 'other' && n !== 'อื่นๆ' && n !== 'อื่น ๆ';
    });

    const isStandardCategory = ticket.status !== 'pending' &&
        ticket.category &&
        filteredCategories.some((c) => c.name === ticket.category);

    const isCustomCategory = ticket.status !== 'pending' &&
        ticket.category &&
        ticket.category !== 'Other' &&
        ticket.category !== 'อื่นๆ' &&
        ticket.category !== 'อื่น ๆ' &&
        !isStandardCategory;

    const [selectedCategory, setSelectedCategory] = useState(
        isStandardCategory ? ticket.category : (isCustomCategory ? 'other' : '')
    );
    const [customCategory, setCustomCategory] = useState(
        isCustomCategory ? ticket.category : ''
    );

    // Triage Form
    const { data: triageData, setData: setTriageData, put: putTriage, processing: triageProcessing, errors: triageErrors } = useForm({
        category: isStandardCategory ? ticket.category : (isCustomCategory ? ticket.category : ''),
        priority: ticket.status !== 'pending' ? (ticket.priority || '') : '',
        escalated_to_team: ticket.status !== 'pending' ? (ticket.escalated_to_team || 'None') : '',
    });

    useEffect(() => {
        if (selectedCategory === 'other') {
            setTriageData('category', customCategory);
        } else {
            setTriageData('category', selectedCategory);
        }
    }, [selectedCategory, customCategory]);

    const submitTriage = (e) => {
        e.preventDefault();
        putTriage(route('tickets.assign', ticket.id), {
            preserveScroll: true,
        });
    };

    // Inline Edit Notes Form
    const { data: notesData, setData: setNotesData, put: putNotes, processing: notesProcessing } = useForm({
        action: 'update_notes',
        why_1: ticket.why_1 || '',
        why_2: ticket.why_2 || '',
        why_3: ticket.why_3 || '',
        root_cause_detail: ticket.root_cause_detail || '',
        resolution_notes: ticket.resolution_notes || '',
    });

    const submitNotes = (e) => {
        e.preventDefault();
        putNotes(route('tickets.updateStatus', ticket.id), {
            preserveScroll: true,
            onSuccess: () => setEditNotesMode(false),
        });
    };

    // Action Forms for Tier 2
    // Analyzing form
    const { data: analysisData, setData: setAnalysisData, put: putAnalysis, processing: analysisProcessing } = useForm({
        action: 'update_analysis',
        why_1: ticket.why_1 || '',
        why_2: ticket.why_2 || '',
        why_3: ticket.why_3 || '',
        root_cause_detail: ticket.root_cause_detail || '',
    });

    // In Progress Form
    const { data: resolveData, setData: setResolveData, put: putResolve, processing: resolveProcessing } = useForm({
        action: 'resolve',
        resolution_notes: ticket.resolution_notes || '',
    });

    const handleSaveNotes = () => {
        if (!resolveData.resolution_notes || !resolveData.resolution_notes.trim()) {
            alert('กรุณาระบุบันทึกการแก้ไขปัญหาเฉพาะหน้าก่อนบันทึก');
            return;
        }
        setIsSavingNotes(true);
        router.put(
            route('tickets.updateStatus', ticket.id),
            {
                action: 'save_notes',
                resolution_notes: resolveData.resolution_notes,
            },
            {
                preserveScroll: true,
                onFinish: () => setIsSavingNotes(false),
            }
        );
    };

    const handleStartAnalyzing = () => {
        setIsStartingAnalyzing(true);
        router.put(
            route('tickets.updateStatus', ticket.id),
            { action: 'start_analyzing' },
            {
                preserveScroll: true,
                onFinish: () => setIsStartingAnalyzing(false),
            }
        );
    };

    // Manager Review Form
    const { data: managerData, setData: setManagerData, put: putManager, processing: managerProcessing, errors: managerErrors } = useForm({
        action: 'close',
        requires_preventive_measure: ticket.requires_preventive_measure === true ? '1' : (ticket.requires_preventive_measure === false ? '0' : ''),
        escalated_to_team: defaultTask1Team || ticket.escalated_to_team || '',
        pcar_cancellation_reason: ticket.pcar_cancellation_reason || '',
    });

    useEffect(() => {
        setManagerData({
            action: 'close',
            requires_preventive_measure: ticket.requires_preventive_measure === true ? '1' : (ticket.requires_preventive_measure === false ? '0' : ''),
            escalated_to_team: ticket.escalated_to_team || defaultTask1Team || '',
            pcar_cancellation_reason: ticket.pcar_cancellation_reason || '',
        });
    }, [ticket.id, ticket.requires_preventive_measure, ticket.preventive_measure, ticket.pcar_no, ticket.escalated_to_team]);

    // Task 2: Preventive Action Form
    const initialSpecific = Array.isArray(ticket.preventive_measure_specific) && ticket.preventive_measure_specific.length > 0
        ? ticket.preventive_measure_specific
        : [{ detail: '', due_date: '' }];

    const initialSystemic = Array.isArray(ticket.preventive_measure_systemic) && ticket.preventive_measure_systemic.length > 0
        ? ticket.preventive_measure_systemic
        : [{ detail: '', due_date: '' }];

    const { data: task2Data, setData: setTask2Data, put: putTask2, processing: task2Processing } = useForm({
        action: 'preventive_action',
        why_1: ticket.why_1 || '',
        why_2: ticket.why_2 || '',
        why_3: ticket.why_3 || '',
        root_cause_detail: ticket.root_cause_detail || '',
        resolution_notes: ticket.resolution_notes || '',
        preventive_measure_specific: initialSpecific,
        preventive_measure_systemic: initialSystemic,
        root_cause_category: ticket.root_cause_category || '',
    });

    // New Comment Form
    const { data: commentData, setData: setCommentData, post: postComment, processing: commentProcessing, reset: resetComment } = useForm({
        message: '',
        attachment: null,
    });

    const submitComment = (e) => {
        e.preventDefault();
        postComment(route('tickets.comments.store', ticket.id), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                resetComment();
                const fileInput = document.getElementById('comment-attachment');
                if (fileInput) fileInput.value = '';
            },
        });
    };

    // Calculate total duration string for Task 1
    let totalDurationTask1 = '';
    if (['closed', 'cancelled'].includes(ticket.status)) {
        const endStr = ticket.status === 'closed' ? (ticket.closed_at || ticket.updated_at) : (ticket.cancelled_at || ticket.updated_at);
        if (ticket.created_at && endStr) {
            const diffMs = Math.max(0, new Date(endStr).getTime() - new Date(ticket.created_at).getTime());
            const mins = Math.floor(diffMs / (1000 * 60));
            const d = Math.floor(mins / (60 * 24));
            const h = Math.floor((mins % (60 * 24)) / 60);
            const m = mins % 60;
            if (d > 0) totalDurationTask1 += `${d} วัน `;
            if (h > 0) totalDurationTask1 += `${h} ชั่วโมง `;
            if (m > 0) totalDurationTask1 += `${m} นาที`;
            if (!totalDurationTask1) totalDurationTask1 = 'น้อยกว่า 1 นาที';
        }
    }

    return (
        <>
            <Head title={`ใบงาน #${ticket.ticket_no} - ITDeskService`} />

            <div className="bg-white border-b border-gray-200 shadow-sm">
                <div className="max-w-7xl mx-auto py-5 px-4 sm:px-6 lg:px-8">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4">
                        <div>
                            <div className="flex items-center gap-3">
                                <h2 className="font-bold text-xl sm:text-2xl text-slate-800 leading-tight">
                                    ใบแจ้งซ่อม #{ticket.ticket_no}
                                </h2>
                                {user.role !== 'user' && ticket.pcar_no && (
                                    <span className={`px-2.5 py-1 rounded-full text-xs font-bold ${
                                        ticket.preventive_measure === 'cancelled'
                                            ? 'bg-rose-50 text-rose-700 border border-rose-200 line-through'
                                            : 'bg-teal-100 text-teal-800 border border-teal-200'
                                    }`}>
                                        PCAR #{ticket.pcar_no} {ticket.preventive_measure === 'cancelled' ? '(ยกเลิก)' : ''}
                                    </span>
                                )}
                                {user.role !== 'user' && ticket.requires_preventive_measure === true && !ticket.pcar_no && (
                                    <span className="px-2.5 py-1 rounded-full text-xs font-bold bg-amber-50 text-amber-800 border border-amber-200">
                                        Task 2: รอช่างกดเริ่มงาน
                                    </span>
                                )}
                            </div>
                            <p className="text-xs sm:text-sm text-slate-500 mt-1">
                                {ticket.company} • {ticket.department || 'ไม่ระบุแผนก'}
                            </p>
                        </div>

                        <div className="flex items-center gap-3">
                            {user.role !== 'user' && Boolean(ticket.pcar_no || ticket.requires_preventive_measure) && (
                                <a
                                    href={route('tickets.print', ticket.id)}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="inline-flex items-center gap-2 px-3.5 py-2 border border-slate-300 shadow-sm text-sm font-bold rounded-xl text-slate-700 bg-white hover:bg-slate-50 hover:border-slate-400 transition"
                                >
                                    <svg className="h-4 w-4 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" />
                                    </svg>
                                    พิมพ์ใบ P-CAR F.4
                                </a>
                            )}
                            <Link
                                href={route('dashboard')}
                                className="inline-flex items-center gap-1.5 px-3.5 py-2 text-sm font-semibold text-slate-600 hover:text-slate-900 bg-slate-100 hover:bg-slate-200 rounded-xl transition"
                            >
                                &larr; แดชบอร์ด
                            </Link>
                        </div>
                    </div>
                </div>
            </div>

            <div className="py-6 sm:py-8 max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                {/* Flash Messages */}
                {flash.success && (
                    <div className="mb-6 p-4 bg-emerald-50 border-l-4 border-emerald-500 rounded-xl text-emerald-800 text-sm font-medium shadow-sm">
                        {flash.success}
                    </div>
                )}
                {flash.error && (
                    <div className="mb-6 p-4 bg-rose-50 border-l-4 border-rose-500 rounded-xl text-rose-800 text-sm font-medium shadow-sm">
                        {flash.error}
                    </div>
                )}

                {/* Cancelled Banner */}
                {ticket.status === 'cancelled' && (
                    <div className="bg-slate-100 border-l-4 border-slate-500 p-5 rounded-2xl shadow-sm mb-6">
                        <div className="flex items-start gap-3">
                            <div className="p-2 bg-slate-200 rounded-xl text-slate-700">
                                <svg className="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M10 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2m7-2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                            </div>
                            <div>
                                <h3 className="text-base font-bold text-slate-800">ใบงานนี้ถูกยกเลิกแล้ว</h3>
                                <p className="mt-1 text-sm text-slate-700">
                                    <strong>เหตุผล:</strong> {ticket.cancellation_reason || 'ไม่ได้ระบุเหตุผล'}
                                </p>
                                <p className="mt-1 text-xs text-slate-500">
                                    ยกเลิกเมื่อ {formatThaiDateTime(ticket.cancelled_at)} โดย {ticket.cancelled_by?.name || 'Unknown'}
                                </p>
                            </div>
                        </div>
                    </div>
                )}

                {/* SLA Visualizer (Visible only to IT Staff, hidden from general users) */}
                {user.role !== 'user' && ticket.sla_due_at && (
                    ['resolved', 'approved', 'closed'].includes(ticket.status) ? (
                        ticket.resolved_at && (
                            <div className={`p-5 rounded-2xl shadow-sm mb-6 flex justify-between items-center border-l-4 ${
                                new Date(ticket.resolved_at) > new Date(ticket.sla_due_at)
                                    ? 'bg-rose-50 border-rose-500 text-rose-800'
                                    : 'bg-emerald-50 border-emerald-500 text-emerald-800'
                            }`}>
                                <div>
                                    <div className="flex items-center gap-2">
                                        <h3 className="text-sm font-bold">
                                            {new Date(ticket.resolved_at) > new Date(ticket.sla_due_at)
                                                ? '⚠️ ส่งมอบงานเรียบร้อยแล้ว (เกินกำหนดเวลา SLA)'
                                                : '✅ ส่งมอบงานเรียบร้อยแล้ว (ภายในกำหนดเวลา SLA)'}
                                        </h3>
                                        <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold ${
                                            new Date(ticket.resolved_at) > new Date(ticket.sla_due_at)
                                                ? 'bg-rose-200 text-rose-800'
                                                : 'bg-emerald-200 text-emerald-800'
                                        }`}>
                                            หยุดนับเวลา SLA แล้ว
                                        </span>
                                    </div>
                                    <p className="text-xs mt-1 text-slate-600">
                                        ส่งมอบงานเมื่อ: {formatThaiDateTime(ticket.resolved_at)} • กำหนด SLA: {formatThaiDateTime(ticket.sla_due_at)}
                                    </p>
                                </div>
                                <div className="text-right">
                                    <span className={`text-xl font-black tracking-wider ${
                                        new Date(ticket.resolved_at) > new Date(ticket.sla_due_at)
                                            ? 'text-rose-700'
                                            : 'text-emerald-700'
                                    }`}>
                                        {new Date(ticket.resolved_at) > new Date(ticket.sla_due_at) ? 'SLA BREACHED' : 'SLA MET'}
                                    </span>
                                    <div className="text-[10px] font-bold text-slate-500 uppercase mt-0.5">
                                        {new Date(ticket.resolved_at) > new Date(ticket.sla_due_at) ? 'เกินกำหนด SLA' : 'ตรงตาม SLA'}
                                    </div>
                                </div>
                            </div>
                        )
                    ) : ticket.status !== 'cancelled' && (
                        <div className={`p-5 rounded-2xl shadow-sm mb-6 flex justify-between items-center border-l-4 transition-colors duration-500 ${
                            isOverdue
                                ? 'bg-rose-50 border-rose-500'
                                : isWarning
                                ? 'bg-amber-50 border-amber-500'
                                : 'bg-indigo-50 border-indigo-500'
                        }`}>
                            <div>
                                <div className="flex items-center gap-2">
                                    <h3 className={`text-sm font-bold ${
                                        isOverdue ? 'text-rose-800' : isWarning ? 'text-amber-800' : 'text-indigo-800'
                                    }`}>
                                        กำหนดส่งมอบงาน (SLA Due Date)
                                    </h3>
                                    {isWarning && !isOverdue && (
                                        <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-200 text-amber-800 animate-pulse">
                                            ใกล้หมดเวลา SLA (เหลือน้อยกว่า 1 ชม.)
                                        </span>
                                    )}
                                    {isOverdue && (
                                        <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-rose-200 text-rose-800 animate-pulse">
                                            เกินกำหนดเวลา SLA แล้ว
                                        </span>
                                    )}
                                </div>
                                <p className={`text-xs mt-1 ${
                                    isOverdue ? 'text-rose-600' : isWarning ? 'text-amber-700' : 'text-indigo-600'
                                }`}>
                                    ภายใน: {formatThaiDateTime(ticket.sla_due_at)}
                                </p>
                            </div>
                            <div className="text-right">
                                <span className={`text-2xl font-black font-mono tracking-wider ${
                                    isOverdue ? 'text-rose-700' : isWarning ? 'text-amber-700' : 'text-indigo-700'
                                }`}>
                                    {timeLeft}
                                </span>
                                <div className={`text-xs font-bold uppercase mt-0.5 ${
                                    isOverdue
                                        ? 'text-rose-600 animate-pulse'
                                        : isWarning
                                        ? 'text-amber-700 font-extrabold animate-pulse'
                                        : 'text-indigo-600'
                                }`}>
                                    {isOverdue ? 'Overdue (เกินกำหนด SLA)' : isWarning ? 'Warning (ใกล้หมดเวลา)' : 'Remaining (เวลาที่เหลือ)'}
                                </div>
                            </div>
                        </div>
                    )
                )}

                <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                    {/* LEFT COLUMN: Main Details & Workflow Actions */}
                    <div className="lg:col-span-2 space-y-6">
                        {/* 1. Problem Description Card */}
                        <div className="bg-white rounded-3xl p-6 sm:p-8 shadow-sm border border-slate-200">
                            <div className="mb-6 border-b border-slate-100 pb-4">
                                <div className="flex flex-wrap items-center justify-between gap-2 mb-1">
                                    <span className="px-3 py-1 bg-slate-100 text-slate-700 rounded-full text-xs font-bold">
                                        หมวดหมู่: {ticket.category || 'อื่นๆ'}
                                    </span>
                                    <span className="text-xs text-slate-500 font-medium">
                                        แจ้งเมื่อ: {formatThaiDateTime(ticket.created_at)}
                                    </span>
                                </div>
                                <h3 className="text-xl sm:text-2xl font-black text-slate-900 mt-2">
                                    {ticket.title}
                                </h3>
                            </div>

                            <div className="mb-6">
                                <h4 className="text-sm font-bold text-slate-700 mb-2">รายละเอียดอาการ:</h4>
                                <div className="bg-slate-50 p-4 sm:p-5 rounded-2xl border border-slate-100 text-slate-700 whitespace-pre-wrap leading-relaxed text-sm sm:text-base">
                                    {ticket.description}
                                </div>
                            </div>

                            {/* Machine Info */}
                            {(ticket.machine_name || ticket.machine_code || ticket.is_machine_stopped !== null) && (
                                <div className="mb-6 p-4 bg-purple-50/50 rounded-2xl border border-purple-100">
                                    <h4 className="text-xs font-bold text-purple-700 uppercase tracking-wider mb-2">ข้อมูลเครื่องจักร / อุปกรณ์</h4>
                                    <div className="grid grid-cols-2 sm:grid-cols-3 gap-3 text-xs sm:text-sm">
                                        <div>
                                            <span className="text-slate-500 block">ชื่ออุปกรณ์:</span>
                                            <span className="font-bold text-slate-800">{ticket.machine_name || '-'}</span>
                                        </div>
                                        <div>
                                            <span className="text-slate-500 block">รหัสอุปกรณ์:</span>
                                            <span className="font-bold text-slate-800">{ticket.machine_code || '-'}</span>
                                        </div>
                                        <div>
                                            <span className="text-slate-500 block">สถานะเครื่องจักร:</span>
                                            <span className={`font-bold ${ticket.is_machine_stopped ? 'text-rose-600' : 'text-emerald-600'}`}>
                                                {ticket.is_machine_stopped ? 'เครื่องจักรหยุดทำงาน' : 'ใช้งานได้ปกติ'}
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            )}

                            {/* Attachments */}
                            {ticket.attachments && ticket.attachments.length > 0 && (
                                <div className="mt-6 border-t border-slate-100 pt-6">
                                    <h4 className="text-sm font-bold text-slate-700 mb-3">
                                        รูปภาพหลักฐาน ({ticket.attachments.length} รูป):
                                    </h4>
                                    <div className="flex flex-wrap gap-4">
                                        {ticket.attachments.map((att, idx) => (
                                            <div
                                                key={idx}
                                                onClick={() => setPreviewImage(att.url)}
                                                className="cursor-pointer group relative border-2 border-slate-100 rounded-2xl overflow-hidden bg-slate-50 p-1.5 shadow-sm hover:shadow-md transition"
                                            >
                                                <img
                                                    src={att.url}
                                                    alt="Evidence"
                                                    className="w-32 h-32 sm:w-40 sm:h-40 object-cover rounded-xl group-hover:scale-105 transition-transform duration-300"
                                                />
                                                <div className="absolute inset-0 bg-slate-900/30 opacity-0 group-hover:opacity-100 transition-opacity flex items-center justify-center text-white text-xs font-bold rounded-xl">
                                                    คลิกเพื่อขยาย
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                </div>
                            )}

                            {/* Root Cause & Resolution Notes Section */}
                            <div>
                                {!editNotesMode ? (
                                    <>
                                        {/* RCA Display */}
                                        {ticket.root_cause_detail && user.role !== 'user' && (
                                            <div className="mt-6 border-t border-slate-100 pt-6">
                                                <div className="flex justify-between items-center mb-3">
                                                    <h4 className="text-sm font-bold text-purple-700 flex items-center gap-2">
                                                        <span>🔍</span> การวิเคราะห์หาสาเหตุ (Root Cause Analysis):
                                                    </h4>
                                                    {canEditNotes && (
                                                        <button
                                                            type="button"
                                                            onClick={() => setEditNotesMode(true)}
                                                            className="text-xs font-bold text-amber-600 hover:text-amber-700 bg-amber-50 hover:bg-amber-100 px-3 py-1.5 rounded-xl border border-amber-200 transition"
                                                        >
                                                            แก้ไขบันทึกการซ่อม
                                                        </button>
                                                    )}
                                                </div>
                                                <div className="bg-purple-50/70 p-4 sm:p-5 rounded-2xl border border-purple-200 text-sm space-y-2.5">
                                                    {ticket.why_1 && (
                                                        <div className="flex gap-2">
                                                            <span className="font-bold text-purple-900 w-16 shrink-0">ทำไม 1:</span>
                                                            <span className="text-slate-800">{ticket.why_1}</span>
                                                        </div>
                                                    )}
                                                    {ticket.why_2 && (
                                                        <div className="flex gap-2">
                                                            <span className="font-bold text-purple-900 w-16 shrink-0">ทำไม 2:</span>
                                                            <span className="text-slate-800">{ticket.why_2}</span>
                                                        </div>
                                                    )}
                                                    {ticket.why_3 && (
                                                        <div className="flex gap-2">
                                                            <span className="font-bold text-purple-900 w-16 shrink-0">ทำไม 3:</span>
                                                            <span className="text-slate-800">{ticket.why_3}</span>
                                                        </div>
                                                    )}
                                                    <div className="flex gap-2 pt-2 border-t border-purple-200">
                                                        <span className="font-bold text-purple-900 w-28 shrink-0">สาเหตุรากเหง้า:</span>
                                                        <span className="font-semibold text-slate-900">{ticket.root_cause_detail}</span>
                                                    </div>
                                                </div>
                                            </div>
                                        )}

                                        {/* Resolution Notes Display */}
                                        {ticket.resolution_notes && (
                                            <div className="mt-6 border-t border-slate-100 pt-6">
                                                <div className="flex justify-between items-center mb-2">
                                                    <h4 className="text-sm font-bold text-emerald-700 flex items-center gap-2">
                                                        <span>✅</span> บันทึกการแก้ไขปัญหาเฉพาะหน้า (Resolution Notes):
                                                    </h4>
                                                    {canEditNotes && !ticket.root_cause_detail && (
                                                        <button
                                                            type="button"
                                                            onClick={() => setEditNotesMode(true)}
                                                            className="text-xs font-bold text-amber-600 hover:text-amber-700 bg-amber-50 hover:bg-amber-100 px-3 py-1.5 rounded-xl border border-amber-200 transition"
                                                        >
                                                            แก้ไขบันทึกการซ่อม
                                                        </button>
                                                    )}
                                                </div>
                                                <div className="bg-emerald-50/70 p-4 sm:p-5 rounded-2xl border border-emerald-200 text-slate-800 text-sm whitespace-pre-wrap leading-relaxed">
                                                    {ticket.resolution_notes}
                                                </div>
                                            </div>
                                        )}
                                    </>
                                ) : (
                                    /* Inline Edit Notes Form */
                                    <div className="mt-6 border-t border-amber-200 pt-6">
                                        <div className="p-5 sm:p-6 bg-amber-50/60 rounded-3xl border border-amber-200">
                                            <h4 className="font-bold text-amber-900 text-base mb-4 pb-2 border-b border-amber-200">
                                                แก้ไขบันทึกการซ่อม (Inline Edit)
                                            </h4>
                                            <form onSubmit={submitNotes} className="space-y-4">
                                                {(ticket.root_cause_detail || isTask2Active) && (
                                                    <div className="space-y-3">
                                                        <div className="flex items-center gap-3">
                                                            <label className="w-20 text-xs font-bold text-slate-700 shrink-0">ทำไม 1 :</label>
                                                            <input
                                                                type="text"
                                                                maxLength={5000}
                                                                value={notesData.why_1}
                                                                onChange={(e) => setNotesData('why_1', e.target.value)}
                                                                className="flex-1 rounded-xl border-slate-300 text-sm focus:border-amber-500 focus:ring-amber-500"
                                                            />
                                                        </div>
                                                        <div className="flex items-center gap-3">
                                                            <label className="w-20 text-xs font-bold text-slate-700 shrink-0">ทำไม 2 :</label>
                                                            <input
                                                                type="text"
                                                                maxLength={5000}
                                                                value={notesData.why_2}
                                                                onChange={(e) => setNotesData('why_2', e.target.value)}
                                                                className="flex-1 rounded-xl border-slate-300 text-sm focus:border-amber-500 focus:ring-amber-500"
                                                            />
                                                        </div>
                                                        <div className="flex items-center gap-3">
                                                            <label className="w-20 text-xs font-bold text-slate-700 shrink-0">ทำไม 3 :</label>
                                                            <input
                                                                type="text"
                                                                maxLength={5000}
                                                                value={notesData.why_3}
                                                                onChange={(e) => setNotesData('why_3', e.target.value)}
                                                                className="flex-1 rounded-xl border-slate-300 text-sm focus:border-amber-500 focus:ring-amber-500"
                                                            />
                                                        </div>
                                                        <div className="pt-2 border-t border-amber-200">
                                                            <label className="block text-xs font-bold text-slate-700 mb-1">สาเหตุรากเหง้า :</label>
                                                            <textarea
                                                                rows={3}
                                                                required
                                                                maxLength={255}
                                                                value={notesData.root_cause_detail}
                                                                onChange={(e) => setNotesData('root_cause_detail', e.target.value)}
                                                                className="w-full rounded-xl border-slate-300 text-sm focus:border-amber-500 focus:ring-amber-500"
                                                            />
                                                            <p className="mt-1 text-right text-[11px] text-slate-500">{notesData.root_cause_detail.length}/255 ตัวอักษร</p>
                                                        </div>
                                                    </div>
                                                )}

                                                <div>
                                                    <label className="block text-xs font-bold text-slate-700 mb-1">
                                                        บันทึกการแก้ไขปัญหาเฉพาะหน้า :
                                                    </label>
                                                    <textarea
                                                        rows={3}
                                                        maxLength={5000}
                                                        value={notesData.resolution_notes}
                                                        onChange={(e) => setNotesData('resolution_notes', e.target.value)}
                                                        className="w-full rounded-xl border-slate-300 text-sm focus:border-amber-500 focus:ring-amber-500"
                                                    />
                                                </div>

                                                <div className="flex justify-end gap-3 pt-2">
                                                    <button
                                                        type="button"
                                                        onClick={() => setEditNotesMode(false)}
                                                        className="px-5 py-2 bg-white text-slate-700 font-bold rounded-xl border border-slate-300 hover:bg-slate-50 text-sm transition"
                                                    >
                                                        ยกเลิก
                                                    </button>
                                                    <button
                                                        type="submit"
                                                        disabled={notesProcessing}
                                                        className="px-6 py-2 bg-amber-600 hover:bg-amber-700 text-white font-bold rounded-xl text-sm shadow transition disabled:opacity-50"
                                                    >
                                                        💾 บันทึกการแก้ไข
                                                    </button>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                )}
                            </div>
                        </div>

                        {/* 2. Action Form for Assigned Team (Tier 2 Workflow) */}
                        {isAssignedTeam && ['assigned', 'analyzing', 'in_progress'].includes(ticket.status) && (
                            <div className="bg-white rounded-3xl p-6 sm:p-8 shadow-sm border-t-4 border-t-emerald-500 border-x border-b border-slate-200">
                                <h3 className="text-lg font-bold text-slate-800 mb-4 flex items-center gap-2">
                                    <span className="p-2 bg-emerald-50 text-emerald-600 rounded-xl">⚙️</span>
                                    การดำเนินการของช่าง (Action)
                                </h3>

                                {/* Step: assigned -> start_analyzing */}
                                {ticket.status === 'assigned' && (
                                    <div className="text-center py-6">
                                        <p className="text-slate-600 mb-5 font-medium">
                                            คุณได้รับมอบหมายงานนี้ กรุณากดปุ่มด้านล่างเพื่อเริ่มต้นกระบวนการสืบสภาพและวิเคราะห์หาสาเหตุ
                                        </p>
                                        <button
                                            type="button"
                                            disabled={isStartingAnalyzing}
                                            onClick={handleStartAnalyzing}
                                            className="px-8 py-3 bg-purple-600 hover:bg-purple-700 disabled:bg-purple-400 text-white font-bold rounded-2xl shadow-md transition-all duration-200 inline-flex items-center gap-2 cursor-pointer disabled:cursor-not-allowed"
                                        >
                                            {isStartingAnalyzing ? (
                                                <>
                                                    <svg className="animate-spin -ml-1 mr-2 h-5 w-5 text-white" fill="none" viewBox="0 0 24 24">
                                                        <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" />
                                                        <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z" />
                                                    </svg>
                                                    กำลังเริ่มดำเนินการ...
                                                </>
                                            ) : (
                                                <>🔍 เริ่มดำเนินการสืบสภาพ</>
                                            )}
                                        </button>
                                    </div>
                                )}

                                {/* Step: analyzing -> update_analysis */}
                                {ticket.status === 'analyzing' && (
                                    <form
                                        onSubmit={(e) => {
                                            e.preventDefault();
                                            putAnalysis(route('tickets.updateStatus', ticket.id), { preserveScroll: true });
                                        }}
                                        className="space-y-4"
                                    >
                                        {/* Investigator Info Banner */}
                                        <div className="flex items-center gap-2.5 p-3.5 bg-purple-50 border border-purple-200 text-purple-900 rounded-2xl text-xs sm:text-sm font-semibold">
                                            <span className="p-1.5 bg-purple-200/80 rounded-lg text-purple-800 text-base shrink-0">🔍</span>
                                            <div>
                                                <p className="font-bold text-purple-950">
                                                    ผู้รับผิดชอบการสืบสภาพ: {ticket.analyzing_by?.name || ticket.analyzingBy?.name || 'ช่างผู้รับมอบหมาย'}
                                                </p>
                                                {ticket.analyzing_at && (
                                                    <p className="text-[11px] text-purple-700 mt-0.5 font-normal">
                                                        เริ่มดำเนินการเมื่อ: {formatThaiDateTime(ticket.analyzing_at)}
                                                    </p>
                                                )}
                                            </div>
                                        </div>

                                        <div className="p-4 bg-purple-50/50 rounded-2xl border border-purple-100 space-y-3">
                                            <h4 className="font-bold text-purple-900 text-sm border-b border-purple-200 pb-2">
                                                การวิเคราะห์หาสาเหตุ (Why-Why Analysis)
                                            </h4>
                                            <div className="flex items-center gap-3">
                                                <label className="w-16 font-bold text-slate-700 text-xs shrink-0">ทำไม 1 :</label>
                                                <input
                                                    type="text"
                                                    maxLength={5000}
                                                    value={analysisData.why_1}
                                                    onChange={(e) => setAnalysisData('why_1', e.target.value)}
                                                    placeholder="เกิดอะไรขึ้น..."
                                                    className="flex-1 rounded-xl border-slate-300 text-sm focus:border-purple-500 focus:ring-purple-500"
                                                />
                                            </div>
                                            <div className="flex items-center gap-3">
                                                <label className="w-16 font-bold text-slate-700 text-xs shrink-0">ทำไม 2 :</label>
                                                <input
                                                    type="text"
                                                    maxLength={5000}
                                                    value={analysisData.why_2}
                                                    onChange={(e) => setAnalysisData('why_2', e.target.value)}
                                                    placeholder="ทำไมจึงเกิดสิ่งนั้น..."
                                                    className="flex-1 rounded-xl border-slate-300 text-sm focus:border-purple-500 focus:ring-purple-500"
                                                />
                                            </div>
                                            <div className="flex items-center gap-3">
                                                <label className="w-16 font-bold text-slate-700 text-xs shrink-0">ทำไม 3 :</label>
                                                <input
                                                    type="text"
                                                    maxLength={5000}
                                                    value={analysisData.why_3}
                                                    onChange={(e) => setAnalysisData('why_3', e.target.value)}
                                                    placeholder="ทำไมจึงเป็นเช่นนั้น..."
                                                    className="flex-1 rounded-xl border-slate-300 text-sm focus:border-purple-500 focus:ring-purple-500"
                                                />
                                            </div>
                                            <div className="pt-2 border-t border-purple-200">
                                                <label className="block text-xs font-bold text-slate-800 mb-1">
                                                    สาเหตุรากเหง้า (Root Cause) <span className="text-rose-500">*</span>
                                                </label>
                                                <textarea
                                                    rows={3}
                                                    required
                                                    maxLength={255}
                                                    value={analysisData.root_cause_detail}
                                                    onChange={(e) => setAnalysisData('root_cause_detail', e.target.value)}
                                                    placeholder="ระบุสาเหตุที่แท้จริงของปัญหา เพื่อเริ่มขั้นตอนการซ่อม..."
                                                    className="w-full rounded-xl border-slate-300 text-sm focus:border-purple-500 focus:ring-purple-500"
                                                />
                                                <p className="mt-1 text-right text-[11px] text-slate-500">{analysisData.root_cause_detail.length}/255 ตัวอักษร</p>
                                            </div>
                                        </div>

                                        <button
                                            type="submit"
                                            disabled={analysisProcessing}
                                            className="w-full py-3 bg-indigo-600 hover:bg-indigo-700 text-white font-bold rounded-2xl shadow transition disabled:opacity-50"
                                        >
                                            💾 บันทึกสาเหตุและเริ่มการแก้ไข
                                        </button>
                                        <p className="text-xs text-slate-500 text-center">
                                            * เมื่อระบุสาเหตุของปัญหา ระบบจะจบบันทึกเวลาสืบสภาพและเริ่มขั้นตอนแก้ไขทันที
                                        </p>
                                    </form>
                                )}

                                {/* Step: in_progress -> save_notes or handover */}
                                {ticket.status === 'in_progress' && (
                                    <div className="space-y-4">
                                        <div>
                                            <div className="flex items-center justify-between mb-2">
                                                <label className="block font-bold text-slate-700 text-sm">
                                                    บันทึกการแก้ไขปัญหาเฉพาะหน้า (Resolution Notes) <span className="text-rose-500">*</span>
                                                </label>
                                                <span className="text-xs text-slate-400">
                                                    สามารถบันทึกเก็บไว้ได้ระหว่างดำเนินงาน
                                                </span>
                                            </div>
                                            <textarea
                                                rows={4}
                                                required
                                                maxLength={5000}
                                                value={resolveData.resolution_notes}
                                                onChange={(e) => setResolveData('resolution_notes', e.target.value)}
                                                placeholder="ระบุวิธีแก้ไข เช่น เปลี่ยนอะไหล่, ซ่อมแซมสายสัญญาณ, หรือตั้งค่าระบบ..."
                                                className="w-full rounded-2xl border-slate-300 text-sm focus:border-emerald-500 focus:ring-emerald-500 leading-relaxed"
                                            />
                                        </div>

                                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-2">
                                            <button
                                                type="button"
                                                disabled={isSavingNotes || resolveProcessing}
                                                onClick={handleSaveNotes}
                                                className="w-full py-3.5 px-4 bg-slate-100 hover:bg-slate-200 text-slate-800 font-bold rounded-2xl border border-slate-300 shadow-sm transition flex items-center justify-center gap-2 cursor-pointer text-sm disabled:opacity-50"
                                            >
                                                <span>💾</span> {isSavingNotes ? 'กำลังบันทึก...' : 'บันทึกข้อมูลการแก้ไข (กำลังดำเนินการ)'}
                                            </button>

                                            <button
                                                type="button"
                                                disabled={isSavingNotes || resolveProcessing}
                                                onClick={() => {
                                                    if (!resolveData.resolution_notes || !resolveData.resolution_notes.trim()) {
                                                        alert('กรุณาระบุบันทึกการแก้ไขปัญหาเฉพาะหน้าก่อนดำเนินการส่งมอบงาน');
                                                        return;
                                                    }
                                                    setShowHandoverModal(true);
                                                }}
                                                className="w-full py-3.5 px-4 bg-emerald-600 hover:bg-emerald-700 text-white font-bold rounded-2xl shadow-md transition flex items-center justify-center gap-2 cursor-pointer text-sm disabled:opacity-50"
                                            >
                                                <span>🤝</span> ส่งมอบงานให้ผู้แจ้ง (รอผู้แจ้งกดรับงาน)
                                            </button>
                                        </div>

                                        <p className="text-xs text-slate-500 text-center">
                                            * กด <strong>"บันทึกข้อมูลการแก้ไข"</strong> เพื่อบันทึกโน้ตไว้โดยสถานะยังคงเป็นกำลังแก้ไข และเมื่อส่งงานให้ผู้แจ้งแล้วจริง ๆ ให้กด <strong>"ส่งมอบงานให้ผู้แจ้ง"</strong> เพื่อเปลี่ยนสถานะเป็นรอผู้แจ้งกดรับงานและหยุดนับเวลา SLA
                                        </p>
                                    </div>
                                )}
                            </div>
                        )}

                        {/* 3. Status Information when Resolved (Waiting for Requester) */}
                        {ticket.status === 'resolved' && (
                            <div className="bg-white rounded-3xl p-6 sm:p-8 shadow-sm border-t-4 border-t-cyan-500 border-x border-b border-slate-200 space-y-4">
                                <div className="flex items-start gap-3">
                                    <div className="p-3 bg-cyan-50 text-cyan-700 rounded-2xl">
                                        <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                        </svg>
                                    </div>
                                    <div>
                                        <h3 className="text-lg font-bold text-slate-800">
                                            สถานะใบงาน: รอผู้แจ้งกดรับงาน
                                        </h3>
                                        <p className="text-sm text-slate-600 mt-1">
                                            ช่างได้ส่งมอบงานเรียบร้อยแล้วเมื่อ <strong className="text-slate-800">{formatThaiDateTime(ticket.resolved_at)}</strong>
                                            {ticket.resolved_by && <span> โดย <strong className="text-slate-800">{ticket.resolved_by.name}</strong></span>}
                                        </p>
                                        <p className="text-xs text-cyan-700 font-semibold mt-2">
                                            ⏱️ ระบบหยุดนับเวลา SLA เรียบร้อยแล้ว ขณะนี้รอผู้แจ้งตรวจสอบผลงานและกดยืนยันรับทราบการแก้ไข
                                        </p>
                                    </div>
                                </div>
                            </div>
                        )}

                        {/* 4. Action Form for Acceptance (Requester / Helpdesk) */}
                        {ticket.status === 'resolved' && (isRequester || isHelpdesk) && (
                            <div className="bg-white rounded-3xl p-6 sm:p-8 shadow-sm border-t-4 border-t-amber-500 border-x border-b border-slate-200">
                                <h3 className="text-lg font-bold text-slate-800 mb-2 flex items-center gap-2">
                                    <span className="p-2 bg-amber-50 text-amber-600 rounded-xl">⭐</span>
                                    รับทราบการแก้ไข (Accept Resolution)
                                </h3>
                                <p className="text-sm text-slate-600 mb-4">
                                    การแก้ไขเสร็จสิ้นและส่งมอบงานแล้ว กรุณากดยืนยันการรับทราบการแก้ไขเพื่อประเมินความพึงพอใจและปิดใบงาน
                                </p>

                                <button
                                    type="button"
                                    disabled={!canAccept}
                                    onClick={() => setShowCsatModal(true)}
                                    className={`w-full py-3.5 px-4 font-bold rounded-2xl shadow transition text-center ${
                                        canAccept
                                            ? 'bg-amber-500 hover:bg-amber-600 text-white cursor-pointer'
                                            : 'bg-slate-200 text-slate-400 cursor-not-allowed'
                                    }`}
                                >
                                    {isRequester
                                        ? '⭐ ยืนยันรับทราบการแก้ไข และให้คะแนนความพึงพอใจ'
                                        : canAccept
                                        ? '⭐ ยืนยันรับงานแทนผู้แจ้ง (เกิน 5 นาทีแล้ว)'
                                        : `⏳ รอผู้แจ้งรับงาน (${acceptTimerFormatted} นาที ก่อน Helpdesk กดแทนได้)`}
                                </button>
                            </div>
                        )}

                        {/* 4. Action Form for Manager Review */}
                        {ticket.status === 'closed' && isManager && (
                            ticket.preventive_measure === 'done' ? (
                                <div className="bg-white rounded-3xl p-6 sm:p-8 shadow-sm border-t-4 border-t-teal-600 border-x border-b border-slate-200">
                                    <div className="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3 mb-4">
                                        <h3 className="text-lg font-bold text-slate-800 flex items-center gap-2">
                                            <span className="p-2 bg-teal-50 text-teal-600 rounded-xl">🛡️</span>
                                            การตรวจสอบจากหัวหน้า (Manager Review)
                                        </h3>
                                        <span className="px-3 py-1 bg-teal-50 text-teal-700 border border-teal-200 rounded-full text-xs font-bold whitespace-nowrap">
                                            🔒 ปิดมาตรการป้องกันแล้ว (ล็อกการแก้ไข)
                                        </span>
                                    </div>
                                    <div className="p-4 bg-slate-50 border border-slate-200 rounded-2xl flex flex-wrap items-center justify-between gap-2 text-xs text-slate-600">
                                        <span>ผลการตรวจสอบ: <strong className="text-teal-700 font-bold">ต้องการมาตรการป้องกัน {ticket.escalated_to_team ? `(ทีม ${ticket.escalated_to_team})` : ''}</strong></span>
                                        {ticket.pcar_closed_at && (
                                            <span>ปิดมาตรการเมื่อ: <strong>{formatThaiDateTime(ticket.pcar_closed_at)}</strong></span>
                                        )}
                                    </div>
                                </div>
                            ) : (
                                <div className="bg-white rounded-3xl p-6 sm:p-8 shadow-sm border-t-4 border-t-slate-800 border-x border-b border-slate-200">
                                    <h3 className="text-lg font-bold text-slate-800 mb-2 flex items-center gap-2">
                                        <span className="p-2 bg-slate-100 text-slate-800 rounded-xl">🛡️</span>
                                        การตรวจสอบจากหัวหน้า (Manager Review)
                                    </h3>
                                    <p className="text-sm text-slate-600 mb-4">
                                        สถานะเคสนี้คือปิดใบงานแล้ว หัวหน้าจำเป็นต้องตรวจสอบเพื่อระบุว่า &quot;ต้องการมาตรการป้องกันปัญหา (Task 2)&quot; หรือไม่
                                    </p>

                                    <form
                                        key={`manager-review-form-${ticket.id}-${ticket.requires_preventive_measure === true ? '1' : (ticket.requires_preventive_measure === false ? '0' : 'null')}-${ticket.preventive_measure || 'none'}`}
                                        autoComplete="off"
                                        onSubmit={(e) => {
                                            e.preventDefault();
                                            putManager(route('tickets.updateStatus', ticket.id), { preserveScroll: true });
                                        }}
                                        className="space-y-4"
                                    >
                                        <div>
                                            <label className="block font-bold text-slate-700 text-sm mb-2">
                                                มาตรการป้องกัน (Preventive Measure) <span className="text-rose-500">*</span>
                                            </label>
                                            <div className="flex items-center gap-6">
                                                <label className="inline-flex items-center gap-2 cursor-pointer">
                                                    <input
                                                        type="radio"
                                                        name="requires_preventive_measure"
                                                        value="1"
                                                        autoComplete="off"
                                                        checked={managerData.requires_preventive_measure === '1'}
                                                        onChange={(e) => {
                                                            const val = e.target.value;
                                                            setManagerData((prev) => ({
                                                                ...prev,
                                                                requires_preventive_measure: val,
                                                                escalated_to_team: val === '1' && !prev.escalated_to_team ? (defaultTask1Team || '') : prev.escalated_to_team,
                                                            }));
                                                        }}
                                                        className="text-slate-800 focus:ring-slate-800"
                                                    />
                                                    <span className="text-sm font-semibold text-slate-800">ต้องการมาตรการป้องกัน</span>
                                                </label>
                                                <label className="inline-flex items-center gap-2 cursor-pointer">
                                                    <input
                                                        type="radio"
                                                        name="requires_preventive_measure"
                                                        value="0"
                                                        autoComplete="off"
                                                        checked={managerData.requires_preventive_measure === '0'}
                                                        onChange={(e) => setManagerData('requires_preventive_measure', e.target.value)}
                                                        className="text-slate-800 focus:ring-slate-800"
                                                    />
                                                    <span className="text-sm font-semibold text-slate-800">ไม่ต้องการมาตรการป้องกัน</span>
                                                </label>
                                            </div>
                                        </div>

                                        {managerData.requires_preventive_measure === '1' && (
                                            <div className="p-4 bg-slate-50 border border-slate-200 rounded-2xl space-y-3">
                                                <label className="block font-bold text-slate-700 text-sm">
                                                    ส่งต่อให้ทีมเฉพาะทางดำเนินการ Task 2 <span className="text-rose-500">*</span>
                                                </label>
                                                <select
                                                    required
                                                    value={managerData.escalated_to_team || ''}
                                                    onChange={(e) => setManagerData('escalated_to_team', e.target.value)}
                                                    className="w-full rounded-xl border-slate-300 text-sm focus:border-slate-800 focus:ring-slate-800"
                                                >
                                                    <option value="" disabled>-- เลือกทีมที่จะมอบหมาย --</option>
                                                    {availableTeams.map((t) => (
                                                        <option key={t.id || t.name} value={t.name}>
                                                            [{t.code}] {t.name}
                                                        </option>
                                                    ))}
                                                </select>
                                                {defaultTask1Team && (
                                                    <p className="text-xs text-slate-500 flex items-center gap-1.5">
                                                        <span className="text-amber-500">💡</span>
                                                        <span>ดึงค่าเริ่มต้นจากทีมที่รับผิดชอบ Task 1 (ท่านสามารถคลิกเปลี่ยนทีมได้ตามความเหมาะสม)</span>
                                                    </p>
                                                )}
                                                {ticket.pcar_no && (
                                                    <div className="p-3 bg-teal-50 border border-teal-200 rounded-xl text-xs text-teal-800 flex items-center gap-2">
                                                        <span>🔄</span>
                                                        <span>เคสนี้เคยออกเลขที่เอกสาร <strong>#{ticket.pcar_no}</strong> ไว้แล้ว ระบบจะนำเลขเดิมกลับมาดำเนินการต่อ (Re-activate) ทันทีที่บันทึก</span>
                                                    </div>
                                                )}
                                            </div>
                                        )}

                                        {managerData.requires_preventive_measure === '0' && isRevertingOrCancellingTask2 && (
                                            <div className="p-4 bg-amber-50/80 border border-amber-200 rounded-2xl space-y-2">
                                                <label className="block font-bold text-amber-900 text-sm">
                                                    เหตุผลการยกเลิก / ไม่ต้องการมาตรการป้องกันแล้ว <span className="text-rose-500">*</span>
                                                </label>
                                                <p className="text-xs text-amber-700">
                                                    เนื่องจากเคสนี้เคยถูกกำหนดให้มีมาตรการป้องกัน{ticket.pcar_no ? ` (รหัส PCAR #${ticket.pcar_no})` : ''} กรุณาระบุเหตุผลที่ยกเลิกหรือไม่ต้องการมาตรการป้องกัน เพื่อเก็บเป็นหลักฐานการตรวจสอบย้อนหลัง
                                                </p>
                                                <textarea
                                                    required
                                                    rows={3}
                                                    autoComplete="off"
                                                    maxLength={5000}
                                                    value={managerData.pcar_cancellation_reason || ''}
                                                    onChange={(e) => setManagerData('pcar_cancellation_reason', e.target.value)}
                                                    placeholder="ระบุเหตุผล เช่น สาเหตุเกิดจาก Human Error โดยตรง และได้ทำการอบรมพนักงานเรียบร้อยแล้ว จึงไม่จำเป็นต้องออกเอกสาร PCAR..."
                                                    className="w-full rounded-xl border-amber-300 text-sm focus:border-amber-600 focus:ring-amber-600 bg-white"
                                                />
                                                {managerErrors?.pcar_cancellation_reason && (
                                                    <p className="text-xs text-rose-600 font-semibold">{managerErrors.pcar_cancellation_reason}</p>
                                                )}
                                            </div>
                                        )}

                                        <button
                                            type="submit"
                                            disabled={managerProcessing}
                                            className="w-full py-3 bg-slate-800 hover:bg-slate-900 text-white font-bold rounded-2xl shadow transition disabled:opacity-50 cursor-pointer"
                                        >
                                            💾 บันทึกผลการตรวจสอบของหัวหน้า
                                        </button>
                                    </form>
                                </div>
                            )
                        )}

                        {/* 5. Task 2: Preventive Action Form (For IT Staff) */}
                        {ticket.requires_preventive_measure === true && user.role !== 'user' && (
                            <div className="bg-white rounded-3xl p-6 sm:p-8 shadow-sm border-t-4 border-t-teal-500 border-x border-b border-slate-200">
                                <h3 className="text-lg font-bold text-slate-800 mb-4 flex items-center gap-2">
                                    <span className="p-2 bg-teal-50 text-teal-600 rounded-xl">🛡️</span>
                                    Task 2: การป้องกันปัญหาไม่ให้เกิดซ้ำ (Preventive Action)
                                </h3>

                                {ticket.preventive_measure === 'assigned' ? (
                                    canStartTask2 ? (
                                        <div className="text-center py-6 bg-teal-50/50 rounded-2xl border border-teal-100 p-6">
                                            <p className="text-teal-900 font-medium mb-4">
                                                ผู้จัดการได้มอบหมายงาน Task 2 ให้กับทีมของคุณ{ticket.escalated_to_team ? ` (${ticket.escalated_to_team})` : ''} กรุณากดปุ่มด้านล่างเพื่อเริ่มดำเนินการป้องกัน (ระบบจะสร้างเลขที่เอกสาร PCAR อัตโนมัติเมื่อกดเริ่มงาน)
                                            </p>
                                            <button
                                                type="button"
                                                onClick={() => router.put(route('tickets.updateStatus', ticket.id), { action: 'start_preventive_measure' })}
                                                className="px-8 py-3 bg-teal-600 hover:bg-teal-700 text-white font-bold rounded-2xl shadow transition cursor-pointer"
                                            >
                                                ▶️ เริ่มดำเนินการป้องกัน (Start Task 2)
                                            </button>
                                        </div>
                                    ) : (
                                        <div className="text-center py-6 bg-slate-50 rounded-2xl border border-slate-200 p-6">
                                            <div className="inline-flex items-center gap-1.5 px-3 py-1 bg-amber-50 border border-amber-200 text-amber-800 rounded-full text-xs font-bold mb-3">
                                                <span>⏳ รอดำเนินการ Task 2</span>
                                            </div>
                                            <p className="text-slate-800 font-bold mb-1 text-sm">
                                                มอบหมายงาน Task 2 ให้กับ{ticket.escalated_to_team ? `ทีม ${ticket.escalated_to_team} (Tier 2)` : 'ช่างเฉพาะทาง (Tier 2)'} เรียบร้อยแล้ว
                                            </p>
                                            <p className="text-xs text-slate-500">
                                                (สิทธิ์การกดเริ่มดำเนินการเป็นของช่างเฉพาะทาง {ticket.escalated_to_team ? `ทีม ${ticket.escalated_to_team} (Tier 2)` : 'Tier 2'} เท่านั้น และระบบจะรันเลขที่เอกสาร PCAR เมื่อช่างกดเริ่มงาน)
                                            </p>
                                        </div>
                                    )
                                ) : (
                                    <form
                                        onSubmit={(e) => {
                                            e.preventDefault();
                                            putTask2(route('tickets.updateStatus', ticket.id), { preserveScroll: true });
                                        }}
                                        className="space-y-6"
                                    >
                                        {/* 3.1 Specific Measures */}
                                        <div className="p-4 sm:p-5 bg-slate-50 rounded-2xl border border-slate-200 space-y-3">
                                            <div className="flex justify-between items-center">
                                                <label className="font-bold text-slate-800 text-sm">
                                                    3.1 มาตรการป้องกันเฉพาะกรณี (Specific Preventive Measure)
                                                </label>
                                                {ticket.preventive_measure !== 'done' && !isManager && (
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            setTask2Data('preventive_measure_specific', [
                                                                ...task2Data.preventive_measure_specific,
                                                                { detail: '', due_date: '' },
                                                            ]);
                                                        }}
                                                        className="text-xs bg-teal-50 text-teal-700 border border-teal-200 hover:bg-teal-100 rounded-lg px-2.5 py-1 font-bold transition"
                                                    >
                                                        + เพิ่มข้อ
                                                    </button>
                                                )}
                                            </div>

                                            {task2Data.preventive_measure_specific.map((m, idx) => (
                                                <div key={idx} className="p-3 bg-white rounded-xl border border-slate-200 space-y-2">
                                                    <textarea
                                                        rows={2}
                                                        disabled={ticket.preventive_measure === 'done' || isManager}
                                                        value={m.detail}
                                                        onChange={(e) => {
                                                            const updated = [...task2Data.preventive_measure_specific];
                                                            updated[idx].detail = e.target.value;
                                                            setTask2Data('preventive_measure_specific', updated);
                                                        }}
                                                        placeholder="ระบุวิธีป้องกันสำหรับเคสนี้..."
                                                        className="w-full rounded-xl border-slate-200 text-sm focus:border-teal-500 focus:ring-teal-500"
                                                    />
                                                    <div className="flex justify-between items-center text-xs">
                                                        <div className="flex items-center gap-2">
                                                            <span className="text-slate-600 font-medium">วันกำหนดเสร็จ:</span>
                                                            <input
                                                                type="date"
                                                                disabled={ticket.preventive_measure === 'done' || isManager}
                                                                value={m.due_date || ''}
                                                                onChange={(e) => {
                                                                    const updated = [...task2Data.preventive_measure_specific];
                                                                    updated[idx].due_date = e.target.value;
                                                                    setTask2Data('preventive_measure_specific', updated);
                                                                }}
                                                                className="rounded-lg border-slate-200 text-xs py-1 px-2"
                                                            />
                                                        </div>
                                                        {task2Data.preventive_measure_specific.length > 1 && ticket.preventive_measure !== 'done' && !isManager && (
                                                            <button
                                                                type="button"
                                                                onClick={() => {
                                                                    const updated = task2Data.preventive_measure_specific.filter((_, i) => i !== idx);
                                                                    setTask2Data('preventive_measure_specific', updated);
                                                                }}
                                                                className="text-rose-500 hover:underline font-bold"
                                                            >
                                                                ลบออก
                                                            </button>
                                                        )}
                                                    </div>
                                                </div>
                                            ))}
                                        </div>

                                        {/* 3.2 Systemic Measures */}
                                        <div className="p-4 sm:p-5 bg-slate-50 rounded-2xl border border-slate-200 space-y-3">
                                            <div className="flex justify-between items-center">
                                                <label className="font-bold text-slate-800 text-sm">
                                                    3.2 มาตรการป้องกันทั้งระบบ (Systemic Preventive Measure)
                                                </label>
                                                {ticket.preventive_measure !== 'done' && !isManager && (
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            setTask2Data('preventive_measure_systemic', [
                                                                ...task2Data.preventive_measure_systemic,
                                                                { detail: '', due_date: '' },
                                                            ]);
                                                        }}
                                                        className="text-xs bg-teal-50 text-teal-700 border border-teal-200 hover:bg-teal-100 rounded-lg px-2.5 py-1 font-bold transition"
                                                    >
                                                        + เพิ่มข้อ
                                                    </button>
                                                )}
                                            </div>

                                            {task2Data.preventive_measure_systemic.map((m, idx) => (
                                                <div key={idx} className="p-3 bg-white rounded-xl border border-slate-200 space-y-2">
                                                    <textarea
                                                        rows={2}
                                                        disabled={ticket.preventive_measure === 'done' || isManager}
                                                        value={m.detail}
                                                        onChange={(e) => {
                                                            const updated = [...task2Data.preventive_measure_systemic];
                                                            updated[idx].detail = e.target.value;
                                                            setTask2Data('preventive_measure_systemic', updated);
                                                        }}
                                                        placeholder="ระบุวิธีป้องกันไม่ให้ปัญหาเกิดซ้ำในระบบ..."
                                                        className="w-full rounded-xl border-slate-200 text-sm focus:border-teal-500 focus:ring-teal-500"
                                                    />
                                                    <div className="flex justify-between items-center text-xs">
                                                        <div className="flex items-center gap-2">
                                                            <span className="text-slate-600 font-medium">วันกำหนดเสร็จ:</span>
                                                            <input
                                                                type="date"
                                                                disabled={ticket.preventive_measure === 'done' || isManager}
                                                                value={m.due_date || ''}
                                                                onChange={(e) => {
                                                                    const updated = [...task2Data.preventive_measure_systemic];
                                                                    updated[idx].due_date = e.target.value;
                                                                    setTask2Data('preventive_measure_systemic', updated);
                                                                }}
                                                                className="rounded-lg border-slate-200 text-xs py-1 px-2"
                                                            />
                                                        </div>
                                                        {task2Data.preventive_measure_systemic.length > 1 && ticket.preventive_measure !== 'done' && !isManager && (
                                                            <button
                                                                type="button"
                                                                onClick={() => {
                                                                    const updated = task2Data.preventive_measure_systemic.filter((_, i) => i !== idx);
                                                                    setTask2Data('preventive_measure_systemic', updated);
                                                                }}
                                                                className="text-rose-500 hover:underline font-bold"
                                                            >
                                                                ลบออก
                                                            </button>
                                                        )}
                                                    </div>
                                                </div>
                                            ))}
                                        </div>

                                        {/* 3.3 PCAR Category */}
                                        <div className="p-4 sm:p-5 bg-slate-50 rounded-2xl border border-slate-200">
                                            <label className="block font-bold text-slate-800 text-sm mb-2">
                                                3.3 สรุปปัญหา/สาเหตุเกิดจาก (P-CAR Category)
                                            </label>
                                            <div className="grid grid-cols-2 sm:grid-cols-5 gap-3 text-xs">
                                                {[
                                                    { cat: 'คน', subs: ['คน - ไม่รู้มาตรฐาน', 'คน - ไม่ทำตามมาตรฐาน', 'คน - ทำตามแล้วยังเกิด'] },
                                                    { cat: 'เครื่องจักร', subs: ['เครื่องจักร - ออกแบบไม่ดี', 'เครื่องจักร - ไม่ได้กำหนดมาตรฐาน'] },
                                                    { cat: 'วัสดุ', subs: ['วัสดุ - ไม่ได้กำหนดมาตรฐาน', 'วัสดุ - กำหนดไม่เหมาะสม'] },
                                                    { cat: 'วิธีการ', subs: ['วิธีการ - ไม่มีมาตรฐาน', 'วิธีการ - กำหนดไม่เหมาะสม'] },
                                                    { cat: 'สิ่งแวดล้อม', subs: ['สิ่งแวดล้อม - ไม่มีมาตรฐาน', 'สิ่งแวดล้อม - กำหนดไม่เหมาะสม'] },
                                                ].map((col) => (
                                                    <div key={col.cat} className="p-3 bg-white rounded-xl border border-slate-200">
                                                        <div className="font-bold text-slate-900 border-b pb-1 mb-2 text-center text-sm">
                                                            {col.cat}
                                                        </div>
                                                        <div className="space-y-1.5">
                                                            {col.subs.map((s) => (
                                                                <label key={s} className="flex items-start gap-1.5 cursor-pointer">
                                                                    <input
                                                                        type="radio"
                                                                        name="root_cause_category"
                                                                        value={s}
                                                                        disabled={ticket.preventive_measure === 'done' || isManager}
                                                                        checked={task2Data.root_cause_category === s}
                                                                        onChange={(e) => setTask2Data('root_cause_category', e.target.value)}
                                                                        className="mt-0.5 text-teal-600 focus:ring-teal-500"
                                                                    />
                                                                    <span className="leading-tight text-slate-700">{s.split(' - ')[1]}</span>
                                                                </label>
                                                            ))}
                                                        </div>
                                                    </div>
                                                ))}
                                            </div>
                                        </div>

                                        {ticket.preventive_measure !== 'done' && !isManager && (
                                            <button
                                                type="submit"
                                                disabled={task2Processing}
                                                className="w-full py-3.5 bg-indigo-600 hover:bg-indigo-700 text-white font-bold rounded-2xl shadow transition disabled:opacity-50"
                                            >
                                                💾 บันทึกข้อมูล Task 2
                                            </button>
                                        )}
                                    </form>
                                )}
                            </div>
                        )}

                        {/* Task 2 Cancelled Notice */}
                        {(ticket.preventive_measure === 'cancelled' || ticket.pcar_cancellation_reason) && ticket.requires_preventive_measure === false && user.role !== 'user' && (
                            <div className="bg-white rounded-3xl p-6 sm:p-8 shadow-sm border-t-4 border-t-rose-500 border-x border-b border-slate-200">
                                <div className="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3 mb-4">
                                    <h3 className="text-lg font-bold text-slate-800 flex items-center gap-2">
                                        <span className="p-2 bg-rose-50 text-rose-600 rounded-xl">🚫</span>
                                        Task 2: มาตรการป้องกันถูกยกเลิก (Preventive Measure Cancelled)
                                    </h3>
                                    {ticket.pcar_no && (
                                        <span className="px-3 py-1 bg-slate-100 text-slate-600 border border-slate-200 rounded-full text-xs font-bold line-through">
                                            PCAR #{ticket.pcar_no}
                                        </span>
                                    )}
                                </div>
                                <div className="p-4 bg-rose-50/70 border border-rose-200 rounded-2xl space-y-3">
                                    <div>
                                        <span className="text-xs font-bold text-rose-900 block mb-1">เหตุผลการยกเลิกมาตรการป้องกัน:</span>
                                        <p className="text-sm text-rose-800 whitespace-pre-wrap leading-relaxed font-medium">
                                            {ticket.pcar_cancellation_reason || 'ไม่ระบุเหตุผล'}
                                        </p>
                                    </div>
                                    <div className="pt-2 border-t border-rose-200/60 flex flex-wrap items-center justify-between text-xs text-rose-700 gap-2">
                                        <span>
                                            ยกเลิกโดย: <strong className="font-bold">{ticket.pcar_cancelled_by?.name || 'หัวหน้า (Manager)'}</strong>
                                        </span>
                                        {ticket.pcar_cancelled_at && (
                                            <span>
                                                เมื่อ: <strong>{formatThaiDateTime(ticket.pcar_cancelled_at)}</strong>
                                            </span>
                                        )}
                                    </div>
                                </div>
                                <p className="text-xs text-slate-500 mt-4">
                                    * หากมีความจำเป็นต้องกลับมาดำเนินการมาตรการป้องกันอีกครั้ง ผู้จัดการ (Manager) สามารถแก้ไขผลการตรวจสอบด้านบนเป็น &quot;ต้องการมาตรการป้องกัน&quot; ได้
                                </p>
                            </div>
                        )}

                        {/* Manager Close Preventive Measure */}
                        {ticket.preventive_measure === 'pending_review' && isManager && (
                            <div className="bg-white rounded-3xl p-6 sm:p-8 shadow-sm border-t-4 border-t-blue-500 border-x border-b border-slate-200">
                                <h3 className="text-lg font-bold text-slate-800 mb-2 flex items-center gap-2">
                                    <span className="p-2 bg-blue-50 text-blue-600 rounded-xl">🏁</span>
                                    ปิดมาตรการป้องกันปัญหา (Close Preventive Action)
                                </h3>
                                <p className="text-sm text-slate-600 mb-4">
                                    ช่างได้บันทึกข้อมูลการป้องกันปัญหา (Task 2) แล้ว กรุณาตรวจสอบข้อมูลและกดยืนยันปิดกระบวนการ
                                </p>
                                <button
                                    type="button"
                                    onClick={() => router.put(route('tickets.updateStatus', ticket.id), { action: 'close_preventive_measure' })}
                                    className="w-full py-3 bg-blue-600 hover:bg-blue-700 text-white font-bold rounded-2xl shadow transition"
                                >
                                    ✅ ยืนยันตรวจสอบและปิดมาตรการป้องกัน
                                </button>
                            </div>
                        )}

                        {/* 6. Requester Details Card */}
                        <div className="bg-white rounded-3xl p-6 sm:p-8 shadow-sm border border-slate-200">
                            <h3 className="text-lg font-bold text-slate-800 mb-4 border-b border-slate-100 pb-2">
                                ข้อมูลผู้แจ้ง (Requester)
                            </h3>
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
                                <div>
                                    <span className="text-xs text-slate-400 font-bold uppercase block">ชื่อผู้แจ้ง</span>
                                    <span className="font-semibold text-slate-800">{ticket.requester_name}</span>
                                    {ticket.actual_user_name && (
                                        <span className="text-xs text-purple-600 block mt-0.5">
                                            (แจ้งแทน: {ticket.actual_user_name})
                                        </span>
                                    )}
                                </div>
                                <div>
                                    <span className="text-xs text-slate-400 font-bold uppercase block">แผนก</span>
                                    <span className="font-semibold text-slate-800">{ticket.department || '-'}</span>
                                </div>
                                <div>
                                    <span className="text-xs text-slate-400 font-bold uppercase block">อีเมล</span>
                                    <span className="font-semibold text-slate-800">{ticket.requester_email}</span>
                                </div>
                                <div>
                                    <span className="text-xs text-slate-400 font-bold uppercase block">เบอร์โทรติดต่อ</span>
                                    <span className="font-semibold text-slate-800">{ticket.requester_phone || '-'}</span>
                                </div>
                                <div className="sm:col-span-2">
                                    <span className="text-xs text-slate-400 font-bold uppercase block">สถานที่ / จุดเกิดปัญหา</span>
                                    <span className="font-semibold text-slate-800">{ticket.location || '-'}</span>
                                </div>
                            </div>
                        </div>

                        {/* 7. CSAT Feedback Card (Hidden from Tier 2 technicians) */}
                        {ticket.rating && !isTier2 && (
                            <div className="bg-white rounded-3xl p-6 sm:p-8 shadow-sm border-t-4 border-t-yellow-400 border-x border-b border-slate-200">
                                <h3 className="text-lg font-bold text-slate-800 mb-3 flex items-center gap-2">
                                    <span className="text-yellow-500">⭐</span> ผลการประเมินความพึงพอใจ (CSAT)
                                </h3>
                                <div className="flex items-center gap-2 mb-3">
                                    <div className="flex text-yellow-400">
                                        {[1, 2, 3, 4, 5].map((star) => (
                                            <svg
                                                key={star}
                                                className={`w-6 h-6 ${star <= ticket.rating ? 'text-yellow-400 fill-current' : 'text-slate-200'}`}
                                                viewBox="0 0 20 20"
                                            >
                                                <path d="M9.049 2.927c.3-.921 1.603-.921 1.902 0l1.07 3.292a1 1 0 00.95.69h3.462c.969 0 1.371 1.24.588 1.81l-2.8 2.034a1 1 0 00-.364 1.118l1.07 3.292c.3.921-.755 1.688-1.54 1.118l-2.8-2.034a1 1 0 00-1.175 0l-2.8 2.034c-.784.57-1.838-.197-1.539-1.118l1.07-3.292a1 1 0 00-.364-1.118L2.98 8.72c-.783-.57-.38-1.81.588-1.81h3.461a1 1 0 00.951-.69l1.07-3.292z" />
                                            </svg>
                                        ))}
                                    </div>
                                    <span className="font-black text-slate-800 text-base">{ticket.rating} / 5</span>
                                </div>
                                {ticket.feedback && (
                                    <div className="p-4 bg-slate-50 rounded-2xl border border-slate-200 text-sm text-slate-700 italic">
                                        "{ticket.feedback}"
                                    </div>
                                )}
                            </div>
                        )}

                        {/* 8. Cancel Ticket Button */}
                        {canCancel && (
                            <div className="bg-white rounded-3xl p-6 shadow-sm border border-rose-200">
                                <h3 className="text-base font-bold text-rose-600 mb-1 flex items-center gap-2">
                                    <span>❌</span> ยกเลิกใบงาน (Cancel Ticket)
                                </h3>
                                <p className="text-xs text-slate-500 mb-4">
                                    หากใบงานนี้ไม่ถูกต้อง แจ้งซ้ำ หรือแก้ไขปัญหาได้เองแล้ว สามารถกดยกเลิกได้
                                </p>
                                <button
                                    type="button"
                                    onClick={() => setShowCancelModal(true)}
                                    className="px-5 py-2.5 bg-rose-50 hover:bg-rose-100 text-rose-600 font-bold rounded-xl border border-rose-200 text-sm transition"
                                >
                                    ขอยกเลิกใบงานนี้
                                </button>
                            </div>
                        )}

                        {/* 9. Real-time Comments Thread */}
                        <div className="bg-white rounded-3xl p-6 sm:p-8 shadow-sm border border-slate-200">
                            <h3 className="text-lg font-bold text-slate-800 mb-4 flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b border-slate-100 pb-3">
                                <span className="flex items-center gap-2">
                                    <span className="p-1.5 bg-indigo-50 text-indigo-600 rounded-lg">💬</span>
                                    พูดคุย / สอบถามข้อมูลเพิ่มเติม
                                </span>
                                <div className="flex items-center gap-2">
                                    <span className="inline-flex items-center gap-1.5 text-xs text-slate-400 font-normal">
                                        <span className="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse" />
                                        อัปเดตทุก 15 วิ
                                    </span>
                                </div>
                            </h3>

                            <div
                                ref={commentsContainerRef}
                                className="space-y-4 mb-6 max-h-96 overflow-y-auto pr-2"
                            >
                                {ticket.comments && ticket.comments.length > 0 ? (
                                    ticket.comments.map((comment) => {
                                        const isMe = comment.user_id === user.id;
                                        return (
                                            <div key={comment.id} className={`flex ${isMe ? 'justify-end' : 'justify-start'}`}>
                                                <div
                                                    className={`p-4 rounded-2xl max-w-[85%] sm:max-w-[75%] border ${
                                                        isMe
                                                            ? 'bg-indigo-50 border-indigo-100 text-indigo-950'
                                                            : 'bg-slate-50 border-slate-200 text-slate-800'
                                                    }`}
                                                >
                                                    <div className="flex justify-between items-center gap-4 mb-1 text-xs font-bold">
                                                        <span className={isMe ? 'text-indigo-700' : 'text-slate-700'}>
                                                            {user.role === 'user' && comment.user?.role !== 'user'
                                                                ? 'เจ้าหน้าที่ไอที (IT Support)'
                                                                : `${comment.user?.name || 'User'} (${comment.user?.role || ''})`}
                                                        </span>
                                                        <span className="text-[10px] text-slate-400 font-normal">
                                                            {formatThaiDateTime(comment.created_at)}
                                                        </span>
                                                    </div>
                                                    <p className="text-sm whitespace-pre-wrap leading-relaxed">{comment.message}</p>
                                                    {comment.attachment_url && (
                                                        <div className="mt-2.5">
                                                            <div
                                                                onClick={() => setPreviewImage(comment.attachment_url)}
                                                                className="cursor-pointer group relative inline-block rounded-xl overflow-hidden border border-slate-200/80 shadow-xs hover:shadow-md transition max-w-[200px]"
                                                            >
                                                                <img
                                                                    src={comment.attachment_url}
                                                                    alt="Chat Attachment"
                                                                    className="max-h-36 object-cover rounded-xl group-hover:scale-105 transition-transform duration-200"
                                                                    loading="lazy"
                                                                />
                                                                <div className="absolute inset-0 bg-slate-900/30 opacity-0 group-hover:opacity-100 transition-opacity flex items-center justify-center text-white text-[11px] font-bold rounded-xl gap-1">
                                                                    <svg className="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0zM10 7v3m0 0v3m0-3h3m-3 0H7" />
                                                                    </svg>
                                                                    <span>ขยายภาพ</span>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    )}
                                                </div>
                                            </div>
                                        );
                                    })
                                ) : (
                                    <div className="text-center py-8 text-slate-400 text-sm border-2 border-dashed border-slate-100 rounded-2xl">
                                        ยังไม่มีข้อความพูดคุย สามารถพิมพ์สอบถามข้อมูลที่นี่ได้
                                    </div>
                                )}
                            </div>

                            {/* New Comment Input */}
                            {!['closed', 'cancelled'].includes(ticket.status) && (
                                <form onSubmit={submitComment} className="border-t border-slate-100 pt-4 space-y-3">
                                    <textarea
                                        rows={3}
                                        maxLength={5000}
                                        value={commentData.message}
                                        onChange={(e) => setCommentData('message', e.target.value)}
                                        placeholder="พิมพ์ข้อความตอบกลับหรือสอบถามที่นี่..."
                                        className="w-full rounded-2xl border-slate-200 text-sm focus:border-indigo-500 focus:ring-indigo-500 p-3.5"
                                    />
                                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-3">
                                        <div>
                                            <label
                                                htmlFor="comment-attachment"
                                                className="cursor-pointer text-xs font-bold text-slate-600 hover:text-indigo-600 flex items-center gap-1.5 p-2 bg-slate-50 hover:bg-slate-100 rounded-xl border border-slate-200 transition"
                                            >
                                                <span>📷</span>
                                                <span>
                                                    {commentData.attachment ? commentData.attachment.name : 'แนบรูปภาพ (ไม่เกิน 5MB)'}
                                                </span>
                                            </label>
                                            <input
                                                id="comment-attachment"
                                                type="file"
                                                accept="image/*"
                                                capture="environment"
                                                onChange={(e) => {
                                                    const file = e.target.files[0];
                                                    if (file && file.size > 5242880) {
                                                        alert('ขนาดไฟล์เกิน 5MB');
                                                        e.target.value = '';
                                                        setCommentData('attachment', null);
                                                    } else {
                                                        setCommentData('attachment', file);
                                                    }
                                                }}
                                                className="hidden"
                                            />
                                        </div>

                                        <button
                                            type="submit"
                                            disabled={commentProcessing || (!commentData.message && !commentData.attachment)}
                                            className="w-full sm:w-auto px-6 py-2.5 bg-indigo-600 hover:bg-indigo-700 text-white font-bold rounded-xl text-sm shadow transition disabled:opacity-50"
                                        >
                                            ส่งข้อความ
                                        </button>
                                    </div>
                                </form>
                            )}
                        </div>
                    </div>

                    {/* RIGHT COLUMN: Triage & Timeline */}
                    <div className="space-y-6">
                        {/* 1. Triage / Assignment Card */}
                        <div className="bg-white rounded-3xl p-6 sm:p-7 shadow-sm border-t-4 border-t-indigo-600 border-x border-b border-slate-200">
                            <h3 className="text-lg font-bold text-slate-800 mb-4 flex items-center gap-2">
                                <span className="p-2 bg-indigo-50 text-indigo-600 rounded-xl">📋</span>
                                {canTriage ? 'ประเมินและจ่ายงาน (Triage)' : 'ข้อมูลการมอบหมาย (Assignment)'}
                            </h3>

                            {canTriage ? (
                                <form onSubmit={submitTriage} className="space-y-4">
                                    <div>
                                        <label className="block text-xs font-bold text-slate-700 mb-1">
                                            หมวดหมู่ปัญหา (Category) <span className="text-rose-500">*</span>
                                        </label>

                                        {selectedCategory !== 'other' ? (
                                            <div className="relative">
                                                <select
                                                    required
                                                    value={selectedCategory}
                                                    onChange={(e) => {
                                                        const val = e.target.value;
                                                        setSelectedCategory(val);
                                                        if (val === 'other') {
                                                            setCustomCategory('');
                                                        }
                                                    }}
                                                    className="w-full rounded-xl border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                >
                                                    <option value="" disabled>-- เลือกหมวดหมู่ปัญหา --</option>
                                                    {filteredCategories.map((cat) => (
                                                        <option key={cat.id || cat.name} value={cat.name}>
                                                            {cat.name}
                                                        </option>
                                                    ))}
                                                    <option value="other">อื่นๆ (พิมพ์ระบุเอง)</option>
                                                </select>
                                            </div>
                                        ) : (
                                            <div className="relative">
                                                <input
                                                    id="custom_category"
                                                    type="text"
                                                    value={customCategory}
                                                    onChange={(e) => setCustomCategory(e.target.value)}
                                                    placeholder="พิมพ์ระบุหมวดหมู่ปัญหาเอง"
                                                    required
                                                    autoFocus
                                                    className="w-full rounded-xl border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500 pr-24"
                                                />
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setSelectedCategory('');
                                                        setCustomCategory('');
                                                    }}
                                                    className="absolute inset-y-0 right-0 pr-3 flex items-center text-xs text-indigo-600 hover:text-indigo-800 font-bold"
                                                >
                                                    กลับไปเลือก
                                                </button>
                                            </div>
                                        )}

                                        {triageErrors?.category && (
                                            <p className="text-xs text-rose-500 mt-1">{triageErrors.category}</p>
                                        )}
                                    </div>

                                    <div>
                                        <label className="block text-xs font-bold text-slate-700 mb-1">
                                            ระดับความเร่งด่วน (Priority) <span className="text-rose-500">*</span>
                                        </label>
                                        <select
                                            required
                                            value={triageData.priority}
                                            onChange={(e) => setTriageData('priority', e.target.value)}
                                            className="w-full rounded-xl border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500"
                                        >
                                            <option value="" disabled>-- เลือกระดับความเร่งด่วน --</option>
                                            <option value="low">ทั่วไป/ต่ำ (Low)</option>
                                            <option value="medium">ปานกลาง (Medium)</option>
                                            <option value="high">สูง (High)</option>
                                            <option value="urgent">ด่วนที่สุด (Urgent)</option>
                                        </select>
                                        {triageErrors?.priority && (
                                            <p className="text-xs text-rose-500 mt-1">{triageErrors.priority}</p>
                                        )}
                                    </div>

                                    <div>
                                        <label className="block text-xs font-bold text-slate-700 mb-1">
                                            ส่งต่อให้ทีม (Escalate To) <span className="text-rose-500">*</span>
                                        </label>
                                        <select
                                            required
                                            value={triageData.escalated_to_team}
                                            onChange={(e) => setTriageData('escalated_to_team', e.target.value)}
                                            className="w-full rounded-xl border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500"
                                        >
                                            <option value="" disabled>-- เลือกการส่งต่องาน --</option>
                                            <option value="None">ไม่ส่งต่อ (Helpdesk จัดการเอง)</option>
                                            {availableTeams.map((t) => (
                                                <option key={t.id || t.name} value={t.name}>
                                                    [{t.code}] {t.name}
                                                </option>
                                            ))}
                                        </select>
                                        <p className="text-[11px] text-slate-400 mt-1">
                                            * เมื่อกดส่งต่อ สถานะจะเปลี่ยนเป็น "มอบหมายแล้ว" โดยอัตโนมัติ
                                        </p>
                                        {triageErrors?.escalated_to_team && (
                                            <p className="text-xs text-rose-500 mt-1">{triageErrors.escalated_to_team}</p>
                                        )}
                                    </div>

                                    <button
                                        type="submit"
                                        disabled={triageProcessing}
                                        className="w-full py-3 bg-indigo-600 hover:bg-indigo-700 text-white font-bold rounded-2xl shadow transition disabled:opacity-50 text-sm"
                                    >
                                        บันทึกการประเมิน
                                    </button>
                                </form>
                            ) : (
                                <div className="space-y-3 text-sm">
                                    <div>
                                        <span className="text-xs text-slate-400 font-bold uppercase block">สถานะใบงาน</span>
                                        <span className="font-bold text-indigo-700">{ticket.status_label}</span>
                                    </div>
                                    <div>
                                        <span className="text-xs text-slate-400 font-bold uppercase block">หมวดหมู่ปัญหา</span>
                                        <span className="font-bold text-slate-800">{ticket.category || 'อื่นๆ'}</span>
                                    </div>
                                    <div>
                                        <span className="text-xs text-slate-400 font-bold uppercase block">ระดับความเร่งด่วน</span>
                                        <span className={`font-bold ${ticket.priority === 'urgent' ? 'text-rose-600' : 'text-slate-800'}`}>
                                            {ticket.priority_label}
                                        </span>
                                    </div>
                                    <div>
                                        <span className="text-xs text-slate-400 font-bold uppercase block">ทีมที่รับผิดชอบ</span>
                                        <span className="font-bold text-slate-800">{ticket.assigned_team_label}</span>
                                    </div>
                                </div>
                            )}
                        </div>

                        {/* 2. Task 1 Timeline */}
                        <div className="bg-white rounded-3xl p-6 sm:p-7 shadow-sm border border-slate-200">
                            <h3 className="text-lg font-bold text-slate-800 mb-4 flex items-center gap-2 border-b border-slate-100 pb-3">
                                <span>⏱️</span> ไทม์ไลน์สถานะ (Timeline)
                            </h3>

                            <div className="relative pl-3 space-y-6">
                                <div className="absolute top-2 bottom-2 left-4 w-0.5 bg-slate-200" />

                                {/* Step 1: Open */}
                                <div className="relative flex items-start gap-4">
                                    <div className="relative flex items-center justify-center w-3 h-3 mt-1.5 z-10 ring-4 ring-white rounded-full bg-blue-500">
                                        {['pending', 'assigned'].includes(ticket.status) && (
                                            <span className="absolute inline-flex h-full w-full rounded-full bg-blue-400 opacity-75 animate-ping" />
                                        )}
                                    </div>
                                    <div>
                                        <p className="text-sm font-bold text-slate-800">1. เปิดเคส / รอดำเนินการ</p>
                                        <p className="text-xs text-slate-500">{formatThaiDateTime(ticket.created_at)}</p>
                                        {user.role !== 'user' && (
                                            <p className="text-xs text-indigo-600 font-medium">โดย: {ticket.requester_name}</p>
                                        )}
                                    </div>
                                </div>

                                {/* Step 2: Analyzing */}
                                <div className={`relative flex items-start gap-4 ${!ticket.analyzing_at ? 'opacity-40' : ''}`}>
                                    <div className={`relative flex items-center justify-center w-3 h-3 mt-1.5 z-10 ring-4 ring-white rounded-full ${ticket.analyzing_at ? 'bg-purple-500' : 'bg-slate-300'}`}>
                                        {ticket.status === 'analyzing' && (
                                            <span className="absolute inline-flex h-full w-full rounded-full bg-purple-400 opacity-75 animate-ping" />
                                        )}
                                    </div>
                                    <div>
                                        <p className="text-sm font-bold text-slate-800">2. สืบสภาพ และวิเคราะห์สาเหตุ</p>
                                        {ticket.analyzing_at ? (
                                            <>
                                                <p className="text-xs text-slate-500">เริ่ม: {formatThaiDateTime(ticket.analyzing_at)}</p>
                                                {ticket.in_progress_at && (
                                                    <p className="text-xs text-slate-500">จบ: {formatThaiDateTime(ticket.in_progress_at)}</p>
                                                )}
                                                {user.role !== 'user' && ticket.analyzing_by && (
                                                    <p className="text-xs text-purple-600 font-medium">บันทึกโดย: {ticket.analyzing_by.name}</p>
                                                )}
                                            </>
                                        ) : (
                                            <p className="text-xs text-slate-400">รอการดำเนินการ</p>
                                        )}
                                    </div>
                                </div>

                                {/* Step 3: In Progress & Resolution */}
                                <div className={`relative flex items-start gap-4 ${!ticket.in_progress_at ? 'opacity-40' : ''}`}>
                                    <div className={`relative flex items-center justify-center w-3 h-3 mt-1.5 z-10 ring-4 ring-white rounded-full ${ticket.in_progress_at ? 'bg-indigo-500' : 'bg-slate-300'}`}>
                                        {ticket.status === 'in_progress' && (
                                            <span className="absolute inline-flex h-full w-full rounded-full bg-indigo-400 opacity-75 animate-ping" />
                                        )}
                                    </div>
                                    <div>
                                        <p className="text-sm font-bold text-slate-800">3. กำลังแก้ไข และส่งมอบงาน</p>
                                        {ticket.in_progress_at ? (
                                            <>
                                                <p className="text-xs text-slate-500">เริ่ม: {formatThaiDateTime(ticket.in_progress_at)}</p>
                                                {ticket.resolved_at && (
                                                    <p className="text-xs text-emerald-600 font-bold">ส่งมอบ: {formatThaiDateTime(ticket.resolved_at)}</p>
                                                )}
                                                {user.role !== 'user' && ticket.resolved_by && (
                                                    <p className="text-xs text-emerald-600 font-medium">ส่งงานโดย: {ticket.resolved_by.name}</p>
                                                )}
                                            </>
                                        ) : (
                                            <p className="text-xs text-slate-400">รอการดำเนินการ</p>
                                        )}
                                    </div>
                                </div>

                                {/* Step 4: Approved */}
                                <div className={`relative flex items-start gap-4 ${!ticket.approved_at ? 'opacity-40' : ''}`}>
                                    <div className={`relative flex items-center justify-center w-3 h-3 mt-1.5 z-10 ring-4 ring-white rounded-full ${ticket.approved_at ? 'bg-emerald-500' : 'bg-slate-300'}`}>
                                        {ticket.status === 'resolved' && (
                                            <span className="absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75 animate-ping" />
                                        )}
                                    </div>
                                    <div>
                                        <p className="text-sm font-bold text-slate-800">
                                            {ticket.approved_at ? '4. ผู้แจ้งรับทราบการแก้ไข' : '4. รอผู้แจ้งกดรับงาน'}
                                        </p>
                                        {ticket.approved_at ? (
                                            <>
                                                <p className="text-xs text-slate-500">{formatThaiDateTime(ticket.approved_at)}</p>
                                                {user.role !== 'user' && ticket.approved_by && (
                                                    <p className="text-xs text-emerald-600 font-medium">รับงานโดย: {ticket.approved_by.name}</p>
                                                )}
                                            </>
                                        ) : (
                                            <p className="text-xs text-slate-400">รอการดำเนินการ</p>
                                        )}
                                    </div>
                                </div>

                                {/* Step 5: Closed */}
                                <div className={`relative flex items-start gap-4 ${!ticket.closed_at ? 'opacity-40' : ''}`}>
                                    <div className={`relative flex items-center justify-center w-3 h-3 mt-1.5 z-10 ring-4 ring-white rounded-full ${ticket.closed_at ? 'bg-slate-800' : 'bg-slate-300'}`}>
                                        {ticket.status === 'approved' && (
                                            <span className="absolute inline-flex h-full w-full rounded-full bg-amber-400 opacity-75 animate-ping" />
                                        )}
                                    </div>
                                    <div>
                                        <p className="text-sm font-bold text-slate-800">
                                            {ticket.closed_at ? '5. ปิดใบงานเรียบร้อย' : '5. รอหัวหน้าปิดใบงาน'}
                                        </p>
                                        {ticket.closed_at ? (
                                            <>
                                                <p className="text-xs text-slate-500">{formatThaiDateTime(ticket.closed_at)}</p>
                                                {user.role !== 'user' && ticket.closed_by && (
                                                    <p className="text-xs text-slate-800 font-medium">ปิดโดย: {ticket.closed_by.name}</p>
                                                )}
                                            </>
                                        ) : (
                                            <p className="text-xs text-slate-400">รอการดำเนินการ</p>
                                        )}
                                    </div>
                                </div>
                            </div>
                        </div>

                        {/* 3. Task 1 Duration Summary */}
                        {user.role !== 'user' && (
                            <div className="bg-white rounded-3xl p-6 shadow-sm border border-slate-200">
                                <h4 className="text-xs font-bold text-slate-400 uppercase tracking-wider mb-3">
                                    สรุปเวลาการทำงาน Task 1
                                </h4>
                                <div className="space-y-2 text-xs sm:text-sm">
                                    <div className="flex justify-between">
                                        <span className="text-slate-500">แจ้งเมื่อ:</span>
                                        <span className="font-semibold text-slate-800">{formatThaiDateTime(ticket.created_at)}</span>
                                    </div>
                                    {totalDurationTask1 && (
                                        <div className="flex justify-between pt-2 border-t border-slate-100">
                                            <span className="text-emerald-700 font-bold">เวลารวมทั้งหมด:</span>
                                            <span className="text-emerald-700 font-black text-sm">{totalDurationTask1}</span>
                                        </div>
                                    )}
                                </div>
                            </div>
                        )}

                        {/* 4. Task 2 Timeline (if required or cancelled) */}
                        {(ticket.requires_preventive_measure || ticket.preventive_measure === 'cancelled' || ticket.pcar_cancellation_reason) && user.role !== 'user' && (
                            <div className="bg-white rounded-3xl p-6 sm:p-7 shadow-sm border border-slate-200">
                                <h3 className="text-lg font-bold text-slate-800 mb-4 flex items-center gap-2 border-b border-slate-100 pb-3">
                                    <span>🛡️</span> ไทม์ไลน์สถานะ Task 2
                                </h3>
                                <div className="space-y-4 text-xs sm:text-sm">
                                    {ticket.pcar_opened_at && (
                                        <div className="p-3 bg-slate-50 rounded-xl">
                                            <span className="text-slate-500 block">เปิด P-CAR เมื่อ:</span>
                                            <span className="font-bold text-slate-800">{formatThaiDateTime(ticket.pcar_opened_at)}</span>
                                        </div>
                                    )}
                                    <div className="p-3 bg-slate-50 rounded-xl">
                                        <span className="text-slate-500 block">สถานะ Task 2:</span>
                                        <span className={`font-bold ${ticket.preventive_measure === 'cancelled' ? 'text-rose-600' : 'text-teal-700'}`}>
                                            {ticket.task2_status_label || (ticket.preventive_measure === 'cancelled' ? 'ยกเลิกมาตรการ' : 'รอดำเนินการ')}
                                        </span>
                                    </div>
                                    {ticket.pcar_cancelled_at && (
                                        <div className="p-3 bg-rose-50 rounded-xl text-rose-900">
                                            <span className="block text-xs font-bold">ยกเลิกมาตรการเมื่อ:</span>
                                            <span className="font-black text-sm">{formatThaiDateTime(ticket.pcar_cancelled_at)}</span>
                                            {ticket.pcar_cancellation_reason && (
                                                <p className="mt-1 text-xs text-rose-700 line-clamp-2">
                                                    เหตุผล: {ticket.pcar_cancellation_reason}
                                                </p>
                                            )}
                                        </div>
                                    )}
                                    {ticket.pcar_closed_at && (
                                        <div className="p-3 bg-teal-50 rounded-xl text-teal-900">
                                            <span className="block text-xs font-bold">ปิดมาตรการเมื่อ:</span>
                                            <span className="font-black text-sm">{formatThaiDateTime(ticket.pcar_closed_at)}</span>
                                        </div>
                                    )}
                                </div>
                            </div>
                        )}
                    </div>
                </div>
            </div>

            {/* Modal 1: Image Zoom */}
            <Modal show={!!previewImage} onClose={() => setPreviewImage(null)} maxWidth="2xl">
                <div className="p-4 bg-slate-900 flex flex-col items-center">
                    <img src={previewImage} alt="Enlarged" className="max-h-[80vh] w-auto rounded-xl object-contain" />
                    <button
                        type="button"
                        onClick={() => setPreviewImage(null)}
                        className="mt-4 px-6 py-2 bg-white/20 hover:bg-white/30 text-white font-bold rounded-xl text-sm transition"
                    >
                        ปิดหน้าต่าง
                    </button>
                </div>
            </Modal>

            {/* Modal 2: CSAT Modal */}
            <Modal show={showCsatModal} onClose={() => setShowCsatModal(false)} maxWidth="md">
                <div className="p-6 sm:p-8 bg-white rounded-3xl">
                    <h3 className="text-xl font-black text-slate-900 text-center mb-1">
                        คุณพึงพอใจกับการบริการมากน้อยเพียงใด?
                    </h3>
                    <p className="text-xs text-slate-500 text-center mb-6">
                        การประเมินของคุณจะช่วยให้ทีม IT พัฒนาการบริการให้ดียิ่งขึ้น
                    </p>

                    {/* Star Rating */}
                    <div className="flex justify-center gap-2 mb-6">
                        {[1, 2, 3, 4, 5].map((star) => (
                            <button
                                key={star}
                                type="button"
                                onClick={() => setCsatRating(star)}
                                onMouseEnter={() => setCsatHover(star)}
                                onMouseLeave={() => setCsatHover(0)}
                                className="focus:outline-none transform hover:scale-110 transition-transform"
                            >
                                <svg
                                    className={`w-10 h-10 transition-colors duration-150 ${
                                        (csatHover || csatRating) >= star ? 'text-yellow-400 fill-current' : 'text-slate-200'
                                    }`}
                                    viewBox="0 0 20 20"
                                >
                                    <path d="M9.049 2.927c.3-.921 1.603-.921 1.902 0l1.07 3.292a1 1 0 00.95.69h3.462c.969 0 1.371 1.24.588 1.81l-2.8 2.034a1 1 0 00-.364 1.118l1.07 3.292c.3.921-.755 1.688-1.54 1.118l-2.8-2.034a1 1 0 00-1.175 0l-2.8 2.034c-.784.57-1.838-.197-1.539-1.118l1.07-3.292a1 1 0 00-.364-1.118L2.98 8.72c-.783-.57-.38-1.81.588-1.81h3.461a1 1 0 00.951-.69l1.07-3.292z" />
                                </svg>
                            </button>
                        ))}
                    </div>

                    <div className="mb-6">
                        <label className="block text-xs font-bold text-slate-700 mb-1">
                            ข้อเสนอแนะเพิ่มเติม (ถ้ามี)
                        </label>
                        <textarea
                            rows={3}
                            value={csatFeedback}
                            onChange={(e) => setCsatFeedback(e.target.value)}
                            placeholder="พิมพ์ข้อเสนอแนะ หรือคำชมเชยที่นี่..."
                            className="w-full rounded-2xl border-slate-300 text-sm focus:border-amber-500 focus:ring-amber-500"
                        />
                    </div>

                    <div className="flex justify-end gap-3">
                        <button
                            type="button"
                            onClick={() => setShowCsatModal(false)}
                            className="px-5 py-2.5 bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold rounded-xl text-sm transition"
                        >
                            ยกเลิก
                        </button>
                        <button
                            type="button"
                            onClick={() => {
                                router.put(
                                    route('tickets.updateStatus', ticket.id),
                                    {
                                        action: 'accept_resolution',
                                        rating: csatRating,
                                        feedback: csatFeedback,
                                    },
                                    {
                                        preserveScroll: true,
                                        onSuccess: () => setShowCsatModal(false),
                                    }
                                );
                            }}
                            className="px-6 py-2.5 bg-amber-500 hover:bg-amber-600 text-white font-bold rounded-xl text-sm shadow transition"
                        >
                            ยืนยันและส่งคะแนน
                        </button>
                    </div>
                </div>
            </Modal>

            {/* Modal 3: Cancel Ticket Modal */}
            <Modal show={showCancelModal} onClose={() => setShowCancelModal(false)} maxWidth="md">
                <div className="p-6 sm:p-8 bg-white rounded-3xl">
                    <h3 className="text-xl font-black text-rose-600 mb-2">
                        ยืนยันการยกเลิกใบงาน
                    </h3>
                    <p className="text-xs text-slate-500 mb-4">
                        กรุณาระบุเหตุผลการยกเลิกใบงาน เพื่อเก็บเป็นประวัติในระบบ
                    </p>

                    <div className="mb-4">
                        <label className="block text-xs font-bold text-slate-700 mb-1">
                            เหตุผลการยกเลิก <span className="text-rose-500">*</span>
                        </label>
                        <textarea
                            rows={3}
                            required
                            maxLength={5000}
                            value={cancelReason}
                            onChange={(e) => setCancelReason(e.target.value)}
                            placeholder="ระบุเหตุผล เช่น แจ้งซ้ำ หรือแก้ปัญหาได้เองแล้ว..."
                            className="w-full rounded-2xl border-slate-300 text-sm focus:border-rose-500 focus:ring-rose-500"
                        />
                    </div>

                    {['analyzing', 'in_progress'].includes(ticket.status) && (
                        <div className="mb-4 p-3 bg-amber-50 border-l-4 border-amber-400 text-amber-800 text-xs rounded-r-xl">
                            <strong>⚠️ คำเตือน:</strong> เคสนี้มีช่างกำลังดำเนินการอยู่ การยกเลิกจะทำให้การปฏิบัติงานถูกระงับทันที
                        </div>
                    )}

                    <div className="flex justify-end gap-3">
                        <button
                            type="button"
                            onClick={() => setShowCancelModal(false)}
                            className="px-5 py-2.5 bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold rounded-xl text-sm transition"
                        >
                            กลับ
                        </button>
                        <button
                            type="button"
                            disabled={!cancelReason.trim()}
                            onClick={() => {
                                router.put(
                                    route('tickets.updateStatus', ticket.id),
                                    {
                                        action: 'cancel',
                                        cancellation_reason: cancelReason,
                                    },
                                    {
                                        preserveScroll: true,
                                        onSuccess: () => setShowCancelModal(false),
                                    }
                                );
                            }}
                            className="px-6 py-2.5 bg-rose-600 hover:bg-rose-700 text-white font-bold rounded-xl text-sm shadow transition disabled:opacity-50"
                        >
                            ยืนยันยกเลิกใบงาน
                        </button>
                    </div>
                </div>
            </Modal>

            {/* Modal 4: Handover Confirmation Modal */}
            <Modal show={showHandoverModal} onClose={() => setShowHandoverModal(false)} maxWidth="lg">
                <div className="p-6 sm:p-8 bg-white rounded-3xl">
                    <div className="flex items-center gap-3 mb-4">
                        <div className="p-3 bg-emerald-100 text-emerald-700 rounded-2xl">
                            <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                            </svg>
                        </div>
                        <div>
                            <h3 className="text-xl font-black text-slate-800">
                                ยืนยันการส่งมอบงานให้ผู้แจ้ง
                            </h3>
                            <p className="text-xs text-slate-500">
                                Ticket #{ticket.ticket_no} - {ticket.title}
                            </p>
                        </div>
                    </div>

                    <div className="bg-slate-50 border border-slate-200 rounded-2xl p-4 mb-4 space-y-3 text-sm">
                        <div>
                            <span className="text-xs font-bold text-slate-500 block">สาเหตุของปัญหา (Root Cause):</span>
                            <span className="text-slate-800">{ticket.root_cause_detail || '-'}</span>
                        </div>
                        <div className="pt-2 border-t border-slate-200">
                            <span className="text-xs font-bold text-slate-500 block">บันทึกการแก้ไขปัญหาเฉพาะหน้า:</span>
                            <span className="text-slate-800 whitespace-pre-wrap leading-relaxed">{resolveData.resolution_notes}</span>
                        </div>
                    </div>

                    <div className="bg-amber-50 border border-amber-200 rounded-2xl p-4 text-xs text-amber-900 mb-6 leading-relaxed space-y-1">
                        <p className="font-bold flex items-center gap-1.5 text-sm text-amber-800">
                            <span>⏱️</span> ระบบจะหยุดนับเวลา SLA ทันที
                        </p>
                        <p>
                            • เมื่อกดยืนยัน ระบบจะเปลี่ยนสถานะเป็น <strong>"รอผู้แจ้งกดรับงาน"</strong> และบันทึกเวลาส่งมอบงาน
                        </p>
                        <p>
                            • ผู้แจ้งจะได้รับการแจ้งเตือนเพื่อเข้ามาตรวจสอบผลงานและกดยืนยันรับทราบการแก้ไข (Accept Resolution) เพื่อปิดใบงานต่อไป
                        </p>
                    </div>

                    <div className="flex justify-end gap-3">
                        <button
                            type="button"
                            onClick={() => setShowHandoverModal(false)}
                            className="px-5 py-2.5 bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold rounded-xl text-sm transition"
                        >
                            ยกเลิก
                        </button>
                        <button
                            type="button"
                            disabled={resolveProcessing}
                            onClick={() => {
                                putResolve(route('tickets.updateStatus', ticket.id), {
                                    preserveScroll: true,
                                    onSuccess: () => setShowHandoverModal(false),
                                });
                            }}
                            className="px-6 py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white font-bold rounded-xl text-sm shadow transition disabled:opacity-50 flex items-center gap-2 cursor-pointer"
                        >
                            {resolveProcessing ? 'กำลังส่งมอบ...' : '✅ ยืนยันส่งมอบงาน'}
                        </button>
                    </div>
                </div>
            </Modal>

            {/* Modal 5: Image Lightbox Modal */}
            <Modal show={!!previewImage} onClose={() => setPreviewImage(null)} maxWidth="2xl">
                <div className="p-4 bg-slate-900 rounded-3xl relative text-center">
                    <button
                        type="button"
                        onClick={() => setPreviewImage(null)}
                        className="absolute top-3 right-3 p-2 text-white/70 hover:text-white bg-white/10 hover:bg-white/20 rounded-full transition cursor-pointer z-10"
                        title="ปิด (Close)"
                    >
                        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                    {previewImage && (
                        <div className="flex flex-col items-center py-2">
                            <img
                                src={previewImage}
                                alt="Preview"
                                className="max-h-[75vh] w-auto max-w-full rounded-2xl object-contain shadow-2xl"
                            />
                            <div className="mt-3 flex items-center gap-3">
                                <a
                                    href={previewImage}
                                    target="_blank"
                                    rel="noreferrer"
                                    download
                                    className="inline-flex items-center gap-1.5 px-4 py-2 bg-white/10 hover:bg-white/20 text-white text-xs font-semibold rounded-xl transition cursor-pointer border border-white/10"
                                >
                                    <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
                                    </svg>
                                    <span>เปิดไฟล์ขนาดเต็ม / ดาวน์โหลด</span>
                                </a>
                            </div>
                        </div>
                    )}
                </div>
            </Modal>
        </>
    );
}
