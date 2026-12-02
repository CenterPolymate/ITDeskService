<!DOCTYPE html>
<html lang="th">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>P-CAR Report - {{ $ticket->pcar_no }}</title>
    <link href="https://fonts.googleapis.com/css2?family=Sarabun:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        body {
            font-family: 'Sarabun', 'Tahoma', 'Leelawadee UI', sans-serif;
            background-color: #f3f4f6;
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
            font-size: 11px;
            line-height: 1.2;
            color: #000;
        }

        .legal-page {
            width: 216mm;
            height: 356mm;
            /* changed from min-height to height */
            background: white;
            margin: 0 auto;
            padding: 5mm;
            box-shadow: 0 0 10px rgba(0, 0, 0, 0.1);
            position: relative;
            display: flex;
            flex-direction: column;
        }

        @page {
            size: Legal;
            margin: 0;
        }

        @media print {
            body {
                background: white;
                padding: 0 !important;
                margin: 0 !important;
            }

            .legal-page {
                box-shadow: none;
                margin: 0;
                padding: 5mm;
                box-sizing: border-box;
                width: 100%;
                height: auto;
                min-height: 0;
                page-break-after: avoid;
                break-after: avoid;
            }
            html, body {
                height: auto !important;
                overflow: visible;
            }

            .no-print {
                display: none !important;
            }
        }

        table {
            border-collapse: collapse;
        }

        td {
            border: 1px solid black;
            padding: 2px 4px;
        }

        .border border-black {
            border: 1px solid black;
        }

        . {
            border-top: 1px solid black;
        }

        . {
            border-bottom: 1px solid black;
        }

        . {
            border-left: 1px solid black;
        }

        . {
            border-right: 1px solid black;
        }

        .section-title {
            text-align: center;
            font-weight: bold;
            font-size: 10px;
        }

        .checkbox {
            display: inline-block;
            width: 10px;
            height: 10px;
            border: 1px solid black;
            margin-right: 4px;
        }

        .val {
            color: #2563eb;
        }

        /* Blue color for dynamic values */

        .dotted-line {
            display: inline-block;
            border-bottom: 1px solid black;
            min-height: 14px;
        }

        .dotted-line {
            display: inline-block;
            border-bottom: 1px dotted black;
            min-height: 14px;
        }

        /* WATERMARK FOR CANCELLED PCAR */
        .watermark-cancelled {
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%) rotate(-25deg);
            pointer-events: none;
            z-index: 50;
            width: 85%;
            max-width: 620px;
            display: flex;
            justify-content: center;
            align-items: center;
        }

        .watermark-inner {
            border: 4px dashed rgba(220, 38, 38, 0.45);
            background-color: rgba(254, 242, 242, 0.22);
            color: #b91c1c;
            padding: 16px 24px;
            border-radius: 14px;
            text-align: center;
            width: 100%;
            box-shadow: 0 0 15px rgba(239, 68, 68, 0.08);
        }

        .watermark-title {
            font-size: 22px;
            font-weight: 900;
            letter-spacing: 1px;
            color: #dc2626;
            margin-bottom: 6px;
            text-transform: uppercase;
        }

        .watermark-reason {
            font-size: 13px;
            font-weight: 600;
            line-height: 1.4;
            color: #991b1b;
            margin-bottom: 6px;
            word-break: break-word;
        }

        .watermark-meta {
            font-size: 10px;
            color: #7f1d1d;
            border-top: 1px dashed rgba(220, 38, 38, 0.3);
            padding-top: 4px;
            margin-top: 4px;
        }
    </style>
    {{-- Tailwind build ในเครื่องแทน cdn.tailwindcss.com (ทำงานได้แม้ไม่มีอินเทอร์เน็ต)
         ต้องโหลดหลัง <style> ด้านบน ให้ลำดับ CSS เหมือนเดิม (CDN แทรกสไตล์ไว้ท้าย <head>) เพื่อคงหน้าตาแบบ Pixel-perfect
         ฟอนต์ Sarabun ยังโหลดจาก Google Fonts หากเข้าไม่ได้จะใช้ฟอนต์ไทยของระบบแทน --}}
    @vite('resources/css/standalone.css')
</head>

<body class="py-4">
    <div class="max-w-[216mm] mx-auto mb-4 no-print flex justify-between">
        <button
            onclick="if (window.history.length > 1) { window.history.back(); } else { window.location.href = '{{ route('tickets.show', $ticket->id) }}'; }"
            class="bg-gray-500 hover:bg-gray-700 text-white font-bold py-2 px-4 rounded">
            &larr; กลับ
        </button>
        <div>
            <button onclick="window.print()"
                class="bg-blue-500 hover:bg-blue-700 text-white font-bold py-2 px-4 rounded">
                พิมพ์ (Print)
            </button>
        </div>
    </div>

    <div class="legal-page">
        @if ($ticket->preventive_measure === 'cancelled' || (! empty($ticket->pcar_cancellation_reason) && $ticket->requires_preventive_measure === false))
            <!-- WATERMARK: P-CAR CANCELLED -->
            <div class="watermark-cancelled">
                <div class="watermark-inner">
                    <div class="watermark-title">⚠️ P-CAR ถูกยกเลิก / CANCELLED</div>
                    @if ($ticket->pcar_cancellation_reason)
                        <div class="watermark-reason">
                            <span class="font-bold">สาเหตุที่ยกเลิก:</span> {{ $ticket->pcar_cancellation_reason }}
                        </div>
                    @endif
                    <div class="watermark-meta">
                        @if ($ticket->pcarCancelledBy)
                            <span>ยกเลิกโดย: {{ $ticket->pcarCancelledBy->name }}</span>
                        @endif
                        @if ($ticket->pcar_cancelled_at)
                            <span class="ml-2">วันที่: {{ $ticket->pcar_cancelled_at->locale('th')->translatedFormat('d F Y H:i น.') }}</span>
                        @endif
                    </div>
                </div>
            </div>
        @endif

        <!-- HEADER -->
        <table class="w-full border border-black border-b-0 text-[10px]" style="table-layout: fixed;">
            <tr>
                <td rowspan="2" class="text-center align-middle border-r-0" style="width: 20%; height: 50px;">
                    <div class="flex flex-col items-center justify-center h-full p-1">
                        <img src="{{ $branding['app_logo'] ?? asset('images/polymate-logo.png') }}" alt="{{ $branding['app_name'] ?? 'Logo' }}"
                            class="max-h-[30px] w-auto object-contain">
                    </div>
                </td>
                <td rowspan="2" class="text-center align-middle font-bold text-[13px] border-l-0 px-1"
                    style="width: 48%;">
                    ใบรายงานการแก้ไขและป้องกันเพื่อซ่อม,ผลิต (FORM 4)<br>
                    <div class="text-[8px] font-normal uppercase leading-tight mt-1">MAINTENANCE CORRECTIVE AND
                        PREVENTIVE ACTION REPORT (P-CAR 4)</div>
                </td>
                <td class="p-1 border-b border-black align-middle" style="width: 22%;">
                    <div class="text-left whitespace-nowrap overflow-hidden flex items-center">
                        <span class="text-[10px]">P-CAR No.</span>
                        <span class="font-bold val ml-1 text-[11px]">{{ $ticket->pcar_no }}</span>
                    </div>
                </td>
                <td class="py-1 px-0 border-b border-black text-center text-[9px] align-middle tracking-tighter whitespace-nowrap overflow-hidden"
                    style="width: 5%;">ผู้ปฏิบัติ</td>
                <td class="py-1 px-0 border-b border-black text-center text-[9px] align-middle tracking-tighter whitespace-nowrap overflow-hidden"
                    style="width: 5%;">เวลา</td>
            </tr>
            <tr>
                <td class="text-center p-1 whitespace-nowrap text-[9px] align-middle">
                    <span class="checkbox"></span> BM
                    <span class="checkbox ml-1"></span> CM
                    <span class="checkbox ml-1"></span> KM
                </td>
                <td
                    class="py-1 px-0 text-center text-[9px] align-middle tracking-tighter whitespace-nowrap overflow-hidden">
                    วิศวกรรม</td>
                <td class="p-1 text-center text-[9px] align-middle">&nbsp;</td>
            </tr>
        </table>

        <!-- MAIN TABLE -->
        <table class="w-full border border-black border-t-0 text-[10px] flex-1" style="table-layout: fixed;">
            <colgroup>
                <col style="width: 8%;">
                <col style="width: 41%;">
                <col style="width: 41%;">
                <col style="width: 5%;">
                <col style="width: 5%;">
            </colgroup>

            <!-- SECTION 1 -->
            <tr>
                <td class="section-title  border-b border-black">สถานภาพ<br>การแจ้งซ่อม<br>,ผลิต<br>ครบถ้วน</td>
                <td colspan="2" class="p-0 border-b border-black align-top">
                    <table class="w-full h-full border-hidden">
                        <tr>
                            <td class="w-1/2 p-1 align-top border-r-0">
                                <div class="mb-[2px] flex items-end"><span class="w-16 shrink-0 inline-block">หน่วยงาน
                                        :</span> <span
                                        class="dotted-line flex-1 val text-left">บริษัท {{ $ticket->user->company ?? '' }} - {{ $ticket->user->department ?? $ticket->department }}</span>
                                </div>
                                <div class="mb-[2px] flex items-end"><span
                                        class="w-16 shrink-0 inline-block">ชื่อผู้แจ้ง :</span> <span
                                        class="dotted-line flex-1 val text-left">{{ $ticket->user->name ?? $ticket->requester_name }}</span>
                                </div>
                                <div class="mb-[2px] flex items-end"><span
                                        class="w-16 shrink-0 inline-block">ชื่อผู้ใช้งาน :</span> <span
                                        class="dotted-line flex-1 text-left val">{{ $ticket->actual_user_name ?? '' }}</span></div>
                                <div class="mb-[2px] flex items-end"><span
                                        class="w-16 shrink-0 inline-block">ชื่อเครื่อง :</span> <span
                                        class="dotted-line flex-1 text-left val">{{ $ticket->machine_name ?? '' }}</span></div>
                                <div class="flex items-end"><span class="w-16 shrink-0 inline-block">รหัสเครื่อง
                                        :</span> <span class="dotted-line flex-1 text-left val">{{ $ticket->machine_code ?? '' }}</span></div>
                            </td>
                            <td class="w-1/2 p-1 align-top border-l-0">
                                <div class="mb-2 whitespace-nowrap text-right pr-4">
                                    วันที่เครื่องขัดข้อง : <span
                                        class="dotted-line w-28 text-center val">{{ $ticket->created_at->locale('th')->translatedFormat('d F Y') }}</span>
                                    เวลา <span
                                        class="dotted-line w-16 text-center val">{{ $ticket->created_at->format('H:i') }}</span>
                                    น.
                                </div>
                                <div class="mb-1 ml-10 flex items-center"><span class="checkbox flex items-center justify-center font-bold">{{ $ticket->is_machine_stopped === 1 ? '✓' : '' }}</span> <span class="ml-2">เครื่องจักรหยุด</span></div>
                                <div class="ml-10 flex items-center"><span class="checkbox flex items-center justify-center font-bold">{{ $ticket->is_machine_stopped === 0 ? '✓' : '' }}</span> <span class="ml-2">เครื่องจักรไม่หยุด</span></div>
                            </td>
                        </tr>
                    </table>
                </td>
                <td rowspan="2" class="section-title  border-b border-black bg-white"
                    style="writing-mode: vertical-rl; transform: rotate(180deg);">ผู้พบปัญหา</td>
                <td rowspan="3" class="align-middle text-center text-[10px] border-b border-black">
                    <div style="margin-top: 60px;">T 1</div>
                </td>
            </tr>

            <!-- SECTION 2 Top -->
            <tr>
                <td rowspan="2" class="section-title  border-b border-black">
                    รายงาน<br>สถานภาพ<br>ของสิ่ง<br>ผิดปกติ<br>อย่างละเอียด</td>
                <td class="p-0 align-top">
                    <!-- หัวข้อปัญหา (2 บรรทัดตายตัว) -->
                    <div class="mb-[4px] px-1 flex mt-1">
                        <span class="font-bold whitespace-nowrap mr-2">หัวข้อปัญหา :</span>
                        <div class="flex-1 dotted-line val text-blue-700 leading-tight pt-[2px] pb-[1px] truncate">
                            {{ $ticket->title }}</div>
                    </div>
                    <div class="mb-[4px] px-1 flex">
                        <div class="flex-1 dotted-line leading-none pb-[2px]"></div>
                    </div>

                    <!-- อาการที่ขัดข้อง (หัวข้อ + 4 บรรทัดตายตัว) -->
                    <div class="px-1 font-bold h-[16px] flex items-end">
                        อาการที่ขัดข้อง :
                    </div>
                    <div class="relative w-full h-[80px] overflow-hidden mb-1">
                        <!-- 4 เส้นบรรทัดพื้นหลังตายตัว -->
                        <div class="absolute top-0 left-0 w-full h-full pointer-events-none flex flex-col px-1">
                            <div class="border-b border-dotted border-black w-full h-[20px]"></div>
                            <div class="border-b border-dotted border-black w-full h-[20px]"></div>
                            <div class="border-b border-dotted border-black w-full h-[20px]"></div>
                            <div class="border-b border-dotted border-black w-full h-[20px]"></div>
                        </div>
                        <!-- ข้อความที่จะไม่ขยายช่องเด็ดขาด -->
                        <div
                            class="relative z-10 px-2 pt-[2px] text-[10px] leading-[20px] val text-blue-700 break-words overflow-hidden h-full">
                            {!! nl2br(e($ticket->description)) !!}</div>
                    </div>
                    <div class="flex-1"></div>
                </td>
                <td class="p-1 border-b border-black align-top">
                    <div class="font-bold">ภาพประกอบ</div>
                    <div class="mt-1 flex justify-center items-center gap-1 w-full h-[110px]">
                        @if ($ticket->attachments && $ticket->attachments->count() > 0)
                            @php $imgCount = $ticket->attachments->count(); @endphp
                            @foreach ($ticket->attachments as $attachment)
                                <img src="{{ route('files.attachment', $attachment->id) }}" alt="Attachment"
                                    class="{{ $imgCount == 1 ? 'max-w-[95%]' : 'max-w-[48%]' }} max-h-full object-contain p-[2px]">
                            @endforeach
                        @elseif ($ticket->attachment_path)
                            <img src="{{ route('files.ticket', $ticket->id) }}" alt="Attachment"
                                class="max-w-[95%] max-h-full object-contain p-[2px]">
                        @endif
                    </div>
                </td>
            </tr>

            <!-- SECTION 2 Bottom -->
            <tr>
                <td class="p-2 border-b border-black border-r-0 align-top h-[75px]">
                    <div class="flex flex-col justify-start h-full pt-1">
                        <div class="flex items-end mb-1">
                            @php
                                $receivedAt = $ticket->assigned_at;
                            @endphp
                            <span class="mr-2 text-[11px]">ลงชื่อ</span>
                            <div
                                class="flex-1 border-b border-dotted border-black text-center val text-[10px] leading-none pb-[2px]">
                                {{ $ticket->requester_name }}</div>
                            <div
                                class="w-28 border-b border-dotted border-black ml-4 text-center val text-[10px] leading-none pb-[2px]">
                                {{ $ticket->created_at->locale('th')->translatedFormat('d F Y') }}</div>
                        </div>
                        <div class="flex mt-1">
                            <span class="mr-2 invisible text-[11px]">ลงชื่อ</span>
                            <div class="flex-1 text-center text-[9px]">( ผู้ขออนุมัติการซ่อม,ผลิต )</div>
                            <div class="w-28 ml-4"></div>
                        </div>
                    </div>
                </td>
                <td class="p-2 border-b border-black border-l-0 align-top h-[75px]">
                    <div class="flex flex-col justify-between h-full pt-1">
                        <div>
                            <div class="flex items-end mb-1">
                                <span class="mr-2 text-[11px]">ลงชื่อ</span>
                                <div
                                    class="flex-1 border-b border-dotted border-black text-center val text-[10px] leading-none pb-[2px]">
                                    {{ $ticket->assignedBy ? $ticket->assignedBy->name : '' }}</div>
                                <div
                                    class="w-28 border-b border-dotted border-black ml-4 text-center val text-[10px] leading-none pb-[2px]">
                                    {{ $receivedAt ? $receivedAt->locale('th')->translatedFormat('d F Y') : '' }}</div>
                            </div>
                            <div class="flex items-end mt-1">
                                <span class="mr-2 invisible text-[11px]">ลงชื่อ</span>
                                <div class="flex-1 text-center text-[9px] pb-[2px] whitespace-nowrap">( ผู้รับแจ้ง :
                                    ฝ่ายวิศวกรรม/ฝ่ายINS )</div>
                                <div class="w-28 ml-4 flex items-end text-[9px]">
                                    <span class="mr-1">เวลา</span>
                                    <div
                                        class="w-16 border-b border-dotted border-black text-center val leading-none pb-[2px]">
                                        {{ $receivedAt ? $receivedAt->format('H:i') : '' }}</div>
                                    <span class="ml-1">น.</span>
                                </div>
                            </div>
                        </div>
                        <div class="flex items-end justify-center mt-3 text-[9px]">
                            @php
                                $t1_minutes = $ticket->assigned_at
                                    ? $ticket->created_at
                                        ->copy()
                                        ->startOfMinute()
                                        ->diffInMinutes($ticket->assigned_at->copy()->startOfMinute())
                                    : '';
                            @endphp
                            <span>เวลาเริ่มหยุดจนถึงแจ้งซ่อม</span>
                            <div
                                class="w-16 border-b border-dotted border-black mx-2 text-center val leading-none pb-[2px]">
                                {{ $t1_minutes }}</div>
                            <span>นาที ( T1 )</span>
                        </div>
                    </div>
                </td>
                <td class="section-title  border-b border-black bg-white"
                    style="writing-mode: vertical-rl; transform: rotate(180deg);">วิศวกรรมและ<br>หน.งาน</td>
            </tr>

            <!-- SECTION 3 รอช่าง -->
            <tr>
                <td class="section-title  border-b border-black">รอช่าง</td>
                <td colspan="2" class="p-1 border-b border-black align-middle text-[9px]">
                    <div class="flex items-end justify-center px-1">
                        @php
                            $t2_minutes =
                                $ticket->analyzing_at && $ticket->assigned_at
                                    ? $ticket->assigned_at
                                        ->copy()
                                        ->startOfMinute()
                                        ->diffInMinutes($ticket->analyzing_at->copy()->startOfMinute())
                                    : '';
                        @endphp
                        <span class="mr-1">ช่างซ่อมถึงหน้างานวันที่</span>
                        <div class="w-28 dotted-line text-center val">
                            {{ $ticket->analyzing_at ? $ticket->analyzing_at->locale('th')->translatedFormat('d F Y') : '' }}
                        </div>
                        <span class="mx-1">เวลา</span>
                        <div class="w-16 dotted-line text-center val">
                            {{ $ticket->analyzing_at ? $ticket->analyzing_at->format('H:i') : '' }}</div><span
                            class="ml-1 mr-8">น.</span>
                        <span class="mr-1">รวม</span>
                        <div class="w-16 dotted-line text-center val leading-none pb-[2px]">{{ $t2_minutes }}</div>
                        <span class="ml-1">นาที ( T2 )</span>
                    </div>
                </td>
                <td class=" border-b border-black">&nbsp;</td>
                <td class="text-center align-middle text-[10px] border-b border-black">T 2</td>
            </tr>

            <!-- SECTION 4 วิเคราะห์ -->
            <tr>
                <td rowspan="2" class="section-title  border-b border-black">ร่วมวิเคราะห์<br>หาสาเหตุ</td>
                <td colspan="2" class="p-1 border-b border-black align-top">
                    <div class="mb-[2px]">การวิเคราะห์หาสาเหตุ</div>
                    <div class="mb-[2px] pl-4 flex"><span class="w-8 whitespace-nowrap mr-2">ทำไม 1</span>
                        <div class="flex-1 dotted-line val px-2 truncate">{{ $ticket->why_1 }}</div>
                    </div>
                    <div class="mb-[2px] pl-4 flex"><span class="w-8 whitespace-nowrap mr-2">ทำไม 2</span>
                        <div class="flex-1 dotted-line val px-2 truncate">{{ $ticket->why_2 }}</div>
                    </div>
                    <div class="mb-[2px] pl-4 flex"><span class="w-8 whitespace-nowrap mr-2">ทำไม 3</span>
                        <div class="flex-1 dotted-line val px-2 truncate">{{ $ticket->why_3 }}</div>
                    </div>
                    <div class="mt-1 flex items-start">
                        <span class="w-28 shrink-0 text-right pr-1">สาเหตุรากเหง้า :</span>
                        <div class="flex-1 dotted-line val px-2 break-words leading-none min-h-[14px] pb-[2px]">
                            {{ $ticket->root_cause_detail }}
                        </div>
                    </div>
                    <div class="mt-1 flex flex-col">
                        <div class="flex mb-1">
                            <span class="w-28 shrink-0 text-right pr-1">ผู้ปฏิบัติงาน : 1.</span>
                            <div class="flex-1 dotted-line val px-2 truncate pb-[2px]">
                                {{ $ticket->pcarAnalyzedBy ? $ticket->pcarAnalyzedBy->name : '' }}</div>
                            <span class="w-12 ml-2 shrink-0">หน่วยงาน</span>
                            <div class="flex-1 dotted-line val px-2 truncate pb-[2px]">
                                {{ $ticket->pcarAnalyzedBy ? $ticket->pcarAnalyzedBy->department : '' }}</div>
                        </div>
                        <div class="flex">
                            <span class="w-28 shrink-0 text-right pr-1">2.</span>
                            <div class="flex-1 dotted-line val px-2 truncate pb-[2px]">
                                {{ $ticket->pcarClosedBy ? $ticket->pcarClosedBy->name : '' }}</div>
                            <span class="w-12 ml-2 shrink-0">หน่วยงาน</span>
                            <div class="flex-1 dotted-line val px-2 truncate pb-[2px]">
                                {{ $ticket->pcarClosedBy ? $ticket->pcarClosedBy->department : '' }}</div>
                        </div>
                    </div>
                </td>
                <td rowspan="2" class="section-title  border-b border-black bg-white"
                    style="writing-mode: vertical-rl; transform: rotate(180deg);">วิศวกรรม</td>
                <td rowspan="2" class="align-middle text-center text-[10px] border-b border-black">T 3</td>
            </tr>
            <tr>
                @php
                    $t3_val =
                        $ticket->analyzing_at && $ticket->in_progress_at
                            ? $ticket->analyzing_at
                                ->copy()
                                ->startOfMinute()
                                ->diffInMinutes($ticket->in_progress_at->copy()->startOfMinute())
                            : null;
                    $calculated_finish = $ticket->analyzing_at && $ticket->in_progress_at ? $ticket->in_progress_at : null;
                @endphp
                <td colspan="2" class="p-1 border-b border-black text-center text-[9px]">
                    เสร็จวันที่ <span
                        class="dotted-line w-28 text-blue-700">{{ $calculated_finish ? $calculated_finish->locale('th')->translatedFormat('d F Y') : '' }}</span>
                    <span class="ml-2">เวลา</span> <span
                        class="dotted-line w-16 text-blue-700">{{ $calculated_finish ? $calculated_finish->format('H:i') : '' }}</span>
                    น.
                    <span class="ml-4">ระยะเวลาวิเคราะห์</span> <span
                        class="dotted-line w-16 text-blue-700">{{ $t3_val !== null ? $t3_val : '' }}</span> นาที ( T3
                    )
                </td>
            </tr>

            <!-- SECTION 5 วัสดุ -->
            <tr>
                <td rowspan="2" class="section-title  border-b border-black">
                    ลงรายการ<br>วัสดุ/อะไหล่<br>ให้ครบถ้วน<br>100 %.</td>
                <td colspan="2" class="p-0 border-b border-black align-top">
                    <div class="text-center font-bold border-b border-black text-[9px] py-[1px]">
                        รายละเอียดค่าใช้จ่ายการซ่อม,วัสดุ / อะไหล่ที่ใช้</div>
                    <table class="w-full text-center border-hidden text-[8px]">
                        <tr class="border-b border-black">
                            <td class="w-[8%] border-r border-black p-[1px]">ลำดับ</td>
                            <td class="w-[30%] border-r border-black p-[1px]">รายการวัสดุที่ใช้</td>
                            <td class="w-[15%] border-r border-black p-[1px]">เอกสารเบิก<br>เลขที่ใบขอซื้อ</td>
                            <td class="w-[12%] border-r border-black p-[1px]">ซื้อจาก<br>บริษัท</td>
                            <td class="w-[10%] border-r border-black p-[1px]">ราคา<br>ต่อหน่วย</td>
                            <td class="w-[10%] border-r border-black p-[1px]">จำนวนเงิน</td>
                            <td class="p-[1px]">หมายเหตุ</td>
                        </tr>
                        @php
                            $parts = $ticket->parts ?? collect();
                            $maxRows = max(4, $parts->count());
                            $totalPrice = 0;
                        @endphp
                        @for ($i = 0; $i < $maxRows; $i++)
                            @php
                                $part = $i < $parts->count() ? $parts[$i] : null;
                                $itemTotal = $part && $part->unit_price ? $part->quantity * $part->unit_price : null;
                                if ($itemTotal) $totalPrice += $itemTotal;
                            @endphp
                            <tr class="border-b border-black h-4 text-blue-700">
                                <td class="border-r border-black p-[1px] text-black">{{ $part ? $i + 1 : '' }}</td>
                                <td class="border-r border-black p-[1px] text-left px-1 truncate">
                                    {{ $part ? $part->part_name . ' (' . $part->quantity . ' ' . $part->unit . ')' : '' }}
                                </td>
                                <td class="border-r border-black p-[1px] px-1 truncate">{{ $part->document_no ?? '' }}</td>
                                <td class="border-r border-black p-[1px] px-1 truncate">{{ $part->vendor ?? '' }}</td>
                                <td class="border-r border-black p-[1px] text-right px-1">{{ $part && $part->unit_price ? number_format($part->unit_price, 2) : '' }}</td>
                                <td class="border-r border-black p-[1px] text-right px-1">{{ $itemTotal ? number_format($itemTotal, 2) : '' }}</td>
                                <td class="p-[1px] text-left px-1 truncate">{{ $part->remarks ?? '' }}</td>
                            </tr>
                        @endfor
                        <tr>
                            <td colspan="3" class="border-r border-black p-[1px]"></td>
                            <td colspan="2" class="border-r border-black bg-gray-100 p-[1px]">ยอดเงินรวม</td>
                            <td class="border-r border-black p-[1px] text-right px-1 text-blue-700 font-bold">{{ $totalPrice > 0 ? number_format($totalPrice, 2) : '' }}</td>
                            <td class="p-[1px]"></td>
                        </tr>
                    </table>
                </td>
                <td rowspan="2" class="section-title  border-b border-black bg-white"
                    style="writing-mode: vertical-rl; transform: rotate(180deg);">วิศวกรรม</td>
                <td rowspan="2" class="align-middle text-center text-[10px] border-b border-black">T 4</td>
            </tr>
            <tr>
                <td colspan="2" class="p-1 border-b border-black text-center text-[9px] whitespace-nowrap">
                    เริ่มวันที่ <span class="dotted-line w-28"></span> เวลา <span
                        class="dotted-line w-8"></span> น.
                    <span class="ml-2">เสร็จวันที่</span> <span class="dotted-line w-28"></span> เวลา <span
                        class="dotted-line w-8"></span> น.
                    <span class="ml-2">ระยะเวลาซ่อมแซม</span> <span class="dotted-line w-10"></span> นาที ( T4 )
                </td>
            </tr>

            <!-- SECTION 6 แก้ไข -->
            <tr>
                <td rowspan="3" class="section-title  border-b border-black">ดำเนินการ<br>แก้ไข</td>
                <td colspan="2" class="p-0 pt-1 align-top">
                    <div class="mb-[4px] px-1 flex mt-1">
                        <span class="mr-2 whitespace-nowrap">การแก้ไข/ซ่อม :</span>
                        <div class="flex-1 dotted-line val text-blue-700 leading-tight pt-[2px] pb-[1px] truncate">
                            {{ $ticket->resolution_notes }}</div>
                    </div>
                    <div class="mb-[4px] px-1 flex">
                        <span class="mr-2 whitespace-nowrap invisible">การแก้ไข/ซ่อม :</span>
                        <div class="flex-1 dotted-line leading-none pb-[2px]"></div>
                    </div>
                    <div class="mb-[4px] px-1 flex">
                        <span class="mr-2 whitespace-nowrap invisible">การแก้ไข/ซ่อม :</span>
                        <div class="flex-1 dotted-line leading-none pb-[2px]"></div>
                    </div>
                </td>
                <td rowspan="3" class="section-title  border-b border-black bg-white"
                    style="writing-mode: vertical-rl; transform: rotate(180deg);">วิศวกรรม</td>
                <td rowspan="3" class="align-middle text-center text-[10px] border-b border-black">T 5</td>
            </tr>
            <tr>
                <td class="p-1 border-r-0 border-black align-top border-b-0 pb-0">
                    <div class="flex mt-1 px-4">
                        <span class="mr-2">ลงชื่อ</span>
                        <div class="flex-1 dotted-line val text-blue-700 text-center pb-[2px]">
                            {{ $ticket->resolvedBy ? $ticket->resolvedBy->name : '' }}</div><span
                            class="ml-2">ผู้ส่งมอบงาน.</span>
                    </div>
                </td>
                <td class="p-1 border-l-0 border-black align-top border-b-0 pb-0">
                    <div class="flex mt-1 px-4">
                        <span class="mr-2">ลงชื่อ</span>
                        <div class="flex-1 dotted-line val text-blue-700 text-center pb-[2px]">
                            {{ $ticket->approved_at ? $ticket->requester_name : '' }}</div><span class="ml-2">ผู้รับงาน</span>
                    </div>
                </td>
            </tr>
            <tr>
                @php
                    $t5_val =
                        $ticket->in_progress_at && $ticket->resolved_at
                            ? $ticket->in_progress_at
                                ->copy()
                                ->startOfMinute()
                                ->diffInMinutes($ticket->resolved_at->copy()->startOfMinute())
                            : null;
                    $t5_start = $ticket->in_progress_at;
                    $t5_finish = $ticket->in_progress_at && $ticket->resolved_at ? $ticket->resolved_at : null;
                @endphp
                <td colspan="2"
                    class="p-1 border-b border-t-0 border-black text-center text-[9px] whitespace-nowrap">
                    เริ่มซ่อมวันที่ <span
                        class="dotted-line w-28 text-blue-700">{{ $t5_start ? $t5_start->locale('th')->translatedFormat('d F Y') : '' }}</span>
                    เวลา <span
                        class="dotted-line w-8 text-blue-700">{{ $t5_start ? $t5_start->format('H:i') : '' }}</span>
                    น.
                    <span class="ml-2">เสร็จวันที่</span> <span
                        class="dotted-line w-28 text-blue-700">{{ $t5_finish ? $t5_finish->locale('th')->translatedFormat('d F Y') : '' }}</span>
                    เวลา <span
                        class="dotted-line w-8 text-blue-700">{{ $t5_finish ? $t5_finish->format('H:i') : '' }}</span>
                    น.
                    <span class="ml-2">เวลารวม</span> <span
                        class="dotted-line w-10 text-blue-700">{{ $t5_val !== null ? $t5_val : '' }}</span> นาที ( T5
                    )
                </td>
            </tr>

            <!-- SECTION 7 ทดสอบ -->
            <tr>
                <td rowspan="2" class="section-title border-b border-black">ทดสอบและ<br>ส่งมอบงาน</td>
                <td class="p-1 border-r-0 border-black align-top border-b-0 pb-0">
                    <div class="flex mt-1 px-4">
                        <span class="mr-2">ลงชื่อ</span>
                        <div class="flex-1 dotted-line val text-blue-700 text-center pb-[2px]">
                            @php
                                $t6_deliverer = '';
                                if ($ticket->status === 'closed') {
                                    $t6_deliverer = $ticket->closedBy?->role === 'helpdesk'
                                        ? $ticket->closedBy->name
                                        : ($ticket->resolvedBy?->name ?? '');
                                }
                            @endphp
                            {{ $t6_deliverer }}</div><span class="ml-2">ผู้ส่งมอบงาน.</span>
                    </div>
                </td>
                <td class="p-1 border-l-0 border-black align-top border-b-0 pb-0">
                    <div class="flex mt-1 px-4">
                        <span class="mr-2">ลงชื่อ</span>
                        <div class="flex-1 dotted-line val text-blue-700 text-center pb-[2px]">
                            {{ $ticket->status === 'closed' ? $ticket->requester_name : '' }}</div><span class="ml-2">ผู้รับงาน</span>
                    </div>
                </td>
                <td rowspan="2" class="section-title border-b border-black bg-white"
                    style="writing-mode: vertical-rl; transform: rotate(180deg);">ผู้ใช้งาน</td>
                <td rowspan="2" class="align-middle text-center text-[10px] border-b border-black">T 6</td>
            </tr>
            <tr>
                @php
                    $t6_val =
                        $ticket->resolved_at && $ticket->closed_at
                            ? $ticket->resolved_at
                                ->copy()
                                ->startOfMinute()
                                ->diffInMinutes($ticket->closed_at->copy()->startOfMinute())
                            : null;
                    $t6_finish = $t5_finish && $t6_val !== null ? $t5_finish->copy()->addMinutes($t6_val) : null;
                @endphp
                <td colspan="2"
                    class="p-1 border-b border-t-0 border-black text-center text-[9px] whitespace-nowrap">
                    ตรวจรับวันที่ <span class="dotted-line w-28 text-blue-700">{{ $t6_finish ? $t6_finish->locale('th')->translatedFormat('d F Y') : '' }}</span>
                    <span class="ml-2">เวลา</span> <span class="dotted-line w-16 text-blue-700">{{ $t6_finish ? $t6_finish->format('H:i') : '' }}</span> น.
                    <span class="ml-2">เวลาในการทดสอบ</span> <span class="dotted-line w-16 text-blue-700">{{ $t6_val !== null ? $t6_val : '' }}</span> นาที ( T6 )
                </td>
            </tr>

            <!-- SECTION 8 ปิดใบงาน -->
            <tr>
                <td class="section-title  border-b border-black">ปิดใบงาน</td>
                <td class="p-1 border-r border-b border-black align-top">
                    <div class="flex mt-1 px-1">
                        <span class="mr-1">ลงชื่อ</span>
                        <div class="flex-1 dotted-line val text-blue-700 text-center pb-[2px]">
                            {{ $ticket->pcarOpenedBy ? $ticket->pcarOpenedBy->name : '' }}</div><span
                            class="ml-1">ผู้จัดการแผนก ซ่อม/สร้าง (BM)</span>
                    </div>
                    <div class="flex mt-1 px-1">
                        <span class="mr-1 ml-6">วันที่</span>
                        <div class="w-28 dotted-line val text-blue-700 text-center pb-[2px]">
                            {{ $ticket->pcar_opened_at ? $ticket->pcar_opened_at->locale('th')->translatedFormat('d F Y') : '' }}
                        </div>
                    </div>
                    <div class="mt-1 flex justify-center gap-4 text-[9px]">
                        <div class="flex items-center"><span
                                class="checkbox flex items-center justify-center font-bold text-[10px]">{{ $ticket->requires_preventive_measure === true ? '✓' : '' }}</span>
                            มีมาตรการป้องกัน</div>
                        <div class="flex items-center"><span
                                class="checkbox flex items-center justify-center font-bold text-[10px]">{{ $ticket->requires_preventive_measure === false ? '✓' : '' }}</span>
                            ไม่มีมาตรการป้องกัน</div>
                    </div>
                </td>
                <td class="p-1 border-b border-black align-middle text-center">
                    @php
                        $t3_minutes =
                            $ticket->analyzing_at && $ticket->in_progress_at
                                ? $ticket->analyzing_at
                                    ->copy()
                                    ->startOfMinute()
                                    ->diffInMinutes($ticket->in_progress_at->copy()->startOfMinute())
                                : null;
                        $t4_minutes =
                            $ticket->in_progress_at && $ticket->resolved_at
                                ? $ticket->in_progress_at
                                    ->copy()
                                    ->startOfMinute()
                                    ->diffInMinutes($ticket->resolved_at->copy()->startOfMinute())
                                : null;
                        $t5_minutes =
                            $ticket->resolved_at && $ticket->approved_at
                                ? $ticket->resolved_at
                                    ->copy()
                                    ->startOfMinute()
                                    ->diffInMinutes($ticket->approved_at->copy()->startOfMinute())
                                : null;
                        $t6_minutes =
                            $ticket->approved_at && $ticket->closed_at
                                ? $ticket->approved_at
                                    ->copy()
                                    ->startOfMinute()
                                    ->diffInMinutes($ticket->closed_at->copy()->startOfMinute())
                                : null;

                        $t_values = array_filter(
                            [
                                isset($t1_minutes) && is_numeric($t1_minutes) ? $t1_minutes : null,
                                isset($t2_minutes) && is_numeric($t2_minutes) ? $t2_minutes : null,
                                $t3_minutes,
                                $t4_minutes,
                                $t5_minutes,
                                $t6_minutes,
                            ],
                            'is_numeric',
                        );

                        $total_minutes = count($t_values) > 0 ? array_sum($t_values) : '';
                    @endphp
                    เวลารวม ( T1+T2+T3+T4+T5+T6 ) = <div
                        class="w-16 border-b border-dotted border-black inline-block mx-1 text-center val leading-none pb-[2px]">
                        {{ $total_minutes }}</div> นาที
                </td>
                <td class="section-title  border-b border-black bg-white"
                    style="writing-mode: vertical-rl; transform: rotate(180deg);">หน.แผนก</td>
                <td class="align-middle text-center text-[10px] border-b border-black"
                    style="writing-mode: vertical-rl; transform: rotate(180deg);">T รวม</td>
            </tr>

            <!-- SECTION 9 ป้องกัน -->
            <tr>
                <td rowspan="2" class="section-title  border-b border-black">ดำเนินการ<br>ป้องกัน</td>
                <td colspan="2" class="p-0 border-b border-black">
                    <table class="w-full h-full text-center border-hidden text-[9px]" style="table-layout: fixed;">
                        <colgroup>
                            <col style="width: 24px;">
                            <col>
                            <col style="width: 20%;">
                            <col style="width: 30%;">
                        </colgroup>
                        <tr class="border-b border-black font-bold">
                            <td colspan="2" class="border-r border-black p-1">มาตรการป้องกัน</td>
                            <td class="border-r border-black p-1">กำหนดเสร็จ</td>
                            <td class="p-1">ผู้รับผิดชอบ</td>
                        </tr>
                        <!-- เฉพาะกรณี 4 rows -->
                        @php
                            $specific_measures = is_array($ticket->preventive_measure_specific) ? $ticket->preventive_measure_specific : [];
                            $systemic_measures = is_array($ticket->preventive_measure_systemic) ? $ticket->preventive_measure_systemic : [];
                        @endphp
                        <!-- เฉพาะกรณี 4 rows -->
                        @for ($i = 0; $i < 4; $i++)
                            <tr class="h-5{{ $i == 3 ? ' border-b border-black' : '' }}" {{ $i == 3 ? 'style="border-bottom-style: solid;"' : '' }}>
                                @if ($i == 0)
                                    <td rowspan="4" class="w-6 border-r border-b border-black section-title"
                                        style="writing-mode: vertical-rl; transform: rotate(180deg);">เฉพาะกรณี</td>
                                @endif
                                <td class="border-r border-black{{ $i < 3 ? ' border-b' : '' }} text-left px-1 val truncate"
                                    style="{{ $i < 3 ? 'border-bottom-style: dotted; ' : '' }}border-right-style: solid;">
                                    {{ $specific_measures[$i]['detail'] ?? '' }}
                                </td>
                                <td class="border-r border-black{{ $i < 3 ? ' border-b' : '' }} val"
                                    style="{{ $i < 3 ? 'border-bottom-style: dotted; ' : '' }}border-right-style: solid;">
                                    {{ isset($specific_measures[$i]['due_date']) && $specific_measures[$i]['due_date'] ? \Carbon\Carbon::parse($specific_measures[$i]['due_date'])->locale('th')->translatedFormat('d F Y') : '' }}
                                </td>
                                <td class="{{ $i < 3 ? 'border-b' : 'border-b-0' }} val text-left px-1 truncate" style="{{ $i < 3 ? 'border-bottom-style: dotted;' : 'border-bottom: none;' }}">
                                    {{ isset($specific_measures[$i]['detail']) && $specific_measures[$i]['detail'] != '' ? ($ticket->pcarAnalyzedBy ? $ticket->pcarAnalyzedBy->name : '') : '' }}
                                </td>
                            </tr>
                        @endfor
                        <!-- ทั้งระบบ 4 rows -->
                        @for ($i = 0; $i < 4; $i++)
                            <tr class="h-5">
                                @if ($i == 0)
                                    <td rowspan="4" class="w-6 border-r border-b border-black section-title"
                                        style="writing-mode: vertical-rl; transform: rotate(180deg);">ทั้งระบบ</td>
                                @endif
                                <td class="border-r border-black{{ $i < 3 ? ' border-b' : '' }} text-left px-1 val truncate"
                                    style="{{ $i < 3 ? 'border-bottom-style: dotted; ' : '' }}border-right-style: solid;">
                                    {{ $systemic_measures[$i]['detail'] ?? '' }}
                                </td>
                                <td class="border-r border-black{{ $i < 3 ? ' border-b' : '' }} val"
                                    style="{{ $i < 3 ? 'border-bottom-style: dotted; ' : '' }}border-right-style: solid;">
                                    {{ isset($systemic_measures[$i]['due_date']) && $systemic_measures[$i]['due_date'] ? \Carbon\Carbon::parse($systemic_measures[$i]['due_date'])->locale('th')->translatedFormat('d F Y') : '' }}
                                </td>
                                <td class="{{ $i < 3 ? 'border-b' : 'border-b-0' }} val text-left px-1 truncate" style="{{ $i < 3 ? 'border-bottom-style: dotted;' : 'border-bottom: none;' }}">
                                    {{ isset($systemic_measures[$i]['detail']) && $systemic_measures[$i]['detail'] != '' ? ($ticket->pcarAnalyzedBy ? $ticket->pcarAnalyzedBy->name : '') : '' }}
                                </td>
                            </tr>
                        @endfor
                    </table>
                </td>
                <td rowspan="2" class="section-title  border-b border-black bg-white"
                    style="writing-mode: vertical-rl; transform: rotate(180deg);">ฝ่ายวิศวกรรม สนับสนุน</td>
                <td rowspan="2" class="align-middle text-center text-[10px] border-b border-black">&nbsp;</td>
            </tr>
            <tr>
                <td colspan="2" class="p-0 border-b border-black align-top">
                    <div class="text-center font-bold border-b border-black text-[9px] py-[1px]">
                        สรุปปัญหา/สาเหตุเกิดจาก</div>
                    <table class="w-full h-full text-center border-hidden text-[8px]">
                        <tr class="border-b border-black">
                            <td class="border-r border-black p-[2px]"><div class="flex items-center justify-center"><span class="checkbox shrink-0 flex items-center justify-center font-bold">{{ str_starts_with($ticket->root_cause_category, 'คน') ? '✓' : '' }}</span><span>คน</span></div></td>
                            <td class="border-r border-black p-[2px]"><div class="flex items-center justify-center"><span class="checkbox shrink-0 flex items-center justify-center font-bold">{{ str_starts_with($ticket->root_cause_category, 'เครื่องจักร') ? '✓' : '' }}</span><span>เครื่องจักร</span></div></td>
                            <td class="border-r border-black p-[2px]"><div class="flex items-center justify-center"><span class="checkbox shrink-0 flex items-center justify-center font-bold">{{ str_starts_with($ticket->root_cause_category, 'วัสดุ') ? '✓' : '' }}</span><span>วัสดุ</span></div></td>
                            <td class="border-r border-black p-[2px]"><div class="flex items-center justify-center"><span class="checkbox shrink-0 flex items-center justify-center font-bold">{{ str_starts_with($ticket->root_cause_category, 'วิธีการ') ? '✓' : '' }}</span><span>วิธีการ</span></div></td>
                            <td class="p-[2px]"><div class="flex items-center justify-center"><span class="checkbox shrink-0 flex items-center justify-center font-bold">{{ str_starts_with($ticket->root_cause_category, 'สิ่งแวดล้อม') ? '✓' : '' }}</span><span>สิ่งแวดล้อม</span></div></td>
                        </tr>
                        <tr class="align-top">
                            <td class="border-r border-black p-[2px] text-left pl-1 pt-1">
                                <div class="h-[14px] flex items-center mb-1"><span class="checkbox flex items-center justify-center font-bold">{{ $ticket->root_cause_category == 'คน - ไม่รู้มาตรฐาน' ? '✓' : '' }}</span>
                                    ไม่รู้มาตรฐาน</div>
                                <div class="h-[14px] flex items-center mb-1"><span class="checkbox flex items-center justify-center font-bold">{{ $ticket->root_cause_category == 'คน - ไม่ทำตามมาตรฐาน' ? '✓' : '' }}</span>
                                    ไม่ทำตามมาตรฐาน</div>
                                <div class="h-[14px] flex items-center"><span class="checkbox flex items-center justify-center font-bold">{{ $ticket->root_cause_category == 'คน - ทำตามแล้วยังเกิด' ? '✓' : '' }}</span>
                                    ทำตามแล้วยังเกิด</div>
                            </td>
                            <td class="border-r border-black p-[2px] text-left pl-1 pt-1">
                                <div class="h-[14px] flex items-center mb-1"><span class="checkbox flex items-center justify-center font-bold">{{ $ticket->root_cause_category == 'เครื่องจักร - ออกแบบไม่ดี' ? '✓' : '' }}</span>
                                    ออกแบบไม่ดี</div>
                                <div class="h-[14px] flex items-center mb-1"><span class="checkbox flex items-center justify-center font-bold">{{ $ticket->root_cause_category == 'เครื่องจักร - ไม่ได้กำหนดมาตรฐาน' ? '✓' : '' }}</span>
                                    ไม่ได้กำหนดมาตรฐาน</div>
                            </td>
                            <td class="border-r border-black p-[2px] text-left pl-1 pt-1">
                                <div class="h-[14px] flex items-center mb-1"><span class="checkbox flex items-center justify-center font-bold">{{ $ticket->root_cause_category == 'วัสดุ - ไม่ได้กำหนดมาตรฐาน' ? '✓' : '' }}</span>
                                    ไม่ได้กำหนดมาตรฐาน</div>
                                <div class="h-[14px] flex items-center mb-1"><span class="checkbox flex items-center justify-center font-bold">{{ $ticket->root_cause_category == 'วัสดุ - กำหนดไม่เหมาะสม' ? '✓' : '' }}</span>
                                    กำหนดไม่เหมาะสม</div>
                            </td>
                            <td class="border-r border-black p-[2px] text-left pl-1 pt-1">
                                <div class="h-[14px] flex items-center mb-1"><span class="checkbox flex items-center justify-center font-bold">{{ $ticket->root_cause_category == 'วิธีการ - ไม่มีมาตรฐาน' ? '✓' : '' }}</span>
                                    ไม่มีมาตรฐาน</div>
                                <div class="h-[14px] flex items-center mb-1"><span class="checkbox flex items-center justify-center font-bold">{{ $ticket->root_cause_category == 'วิธีการ - กำหนดไม่เหมาะสม' ? '✓' : '' }}</span>
                                    กำหนดไม่เหมาะสม</div>
                            </td>
                            <td class="p-[2px] text-left pl-1 pt-1">
                                <div class="h-[14px] flex items-center mb-1"><span class="checkbox flex items-center justify-center font-bold">{{ $ticket->root_cause_category == 'สิ่งแวดล้อม - ไม่มีมาตรฐาน' ? '✓' : '' }}</span>
                                    ไม่มีมาตรฐาน</div>
                                <div class="h-[14px] flex items-center mb-1"><span class="checkbox flex items-center justify-center font-bold">{{ $ticket->root_cause_category == 'สิ่งแวดล้อม - กำหนดไม่เหมาะสม' ? '✓' : '' }}</span>
                                    กำหนดไม่เหมาะสม</div>
                            </td>
                        </tr>
                    </table>
                </td>
            </tr>

            <!-- SECTION 10 ปิดมาตรการ -->
            <tr>
                <td class="section-title  border-b-0 border-black">ปิดมาตรการ<br>ป้องกัน</td>
                <td class="p-1 border-r border-b-0 border-black align-top">
                    <div class="flex mt-4 px-4 text-[9px]">
                        <span class="mr-2">ลงชื่อ</span>
                        <div class="flex-1 dotted-line border-black"></div><span
                            class="ml-2">ผจก.ฝ่ายที่รับผิดชอบ</span>
                    </div>
                    <div class="flex mt-1 px-4 text-[9px] justify-center">
                        <span class="mr-2">วันที่</span>
                        <div class="w-44 dotted-line border-black"></div>
                    </div>
                </td>
                <td class="p-1 border-b-0 border-black align-top">
                    <div class="flex mt-4 px-4 text-[9px]">
                        <span class="mr-2">ลงชื่อ</span>
                        <div class="flex-1 dotted-line border-black"></div><span class="ml-2">Asst. QMR/QMR</span>
                    </div>
                    <div class="flex mt-1 px-4 text-[9px] justify-center">
                        <span class="mr-2">วันที่</span>
                        <div class="w-44 dotted-line border-black"></div>
                    </div>
                </td>
                <td class="section-title  border-b-0 border-black bg-white"
                    style="writing-mode: vertical-rl; transform: rotate(180deg);">QMR</td>
                <td class="border-b-0 border-black">&nbsp;</td>
            </tr>
        </table>

        <!-- FOOTER INFO -->
        <div class="flex justify-between text-[8px] mt-1 px-1 font-bold">
            <div>วันที่มีผลบังคับใช้ 15 มกราคม 2561</div>
            <div>ISSUE : C</div>
            <div>FS - A13 - 004</div>
        </div>
    </div>
    <script>
        (function () {
            var mm = 96 / 25.4;
            var availableHeight = 344 * mm; // Legal 356mm - margin 5mm x2 - safety

            function fitToPage() {
                var page = document.querySelector('.legal-page');
                if (!page) { return; }
                page.style.zoom = '';
                page.style.height = 'auto';
                var contentHeight = page.offsetHeight - (10 * mm); // ตัด padding ฝั่งหน้าจอ (5mm x2)
                if (contentHeight > availableHeight) {
                    page.style.zoom = (availableHeight / contentHeight).toFixed(4);
                }
            }

            function resetFit() {
                var page = document.querySelector('.legal-page');
                if (!page) { return; }
                page.style.zoom = '';
                page.style.height = '';
            }

            window.addEventListener('beforeprint', fitToPage);
            window.addEventListener('afterprint', resetFit);
        })();
    </script>
</body>

</html>
