<?php

namespace App\Services;

use App\Models\HelpdeskCase;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * ออกเลขที่เอกสารแบบ Running Number รายเดือน (เช่น IT-202612-0001, PCAR-202612-0001)
 * ใช้ร่วมกันทั้งหน้าเว็บและ LINE OA และป้องกันเลขชนกันเมื่อมีการเปิดเคสพร้อมกัน
 * โดยอาศัย Unique Index ของฐานข้อมูล: หากบันทึกแล้วเลขซ้ำ จะคำนวณเลขใหม่แล้วลองอีกครั้ง
 */
class TicketNumberService
{
    public const TICKET_PREFIX = 'IT';

    public const PCAR_PREFIX = 'PCAR';

    private const MAX_ATTEMPTS = 5;

    /**
     * สร้างใบงานใหม่พร้อมเลขที่ใบงาน IT-YYYYMM-XXXX
     *
     * @param  array<string, mixed>  $attributes
     */
    public function createTicket(array $attributes): HelpdeskCase
    {
        return $this->retryOnDuplicate(function () use ($attributes): HelpdeskCase {
            return HelpdeskCase::create([
                ...$attributes,
                'ticket_no' => $this->next('ticket_no', self::TICKET_PREFIX),
            ]);
        });
    }

    /**
     * ออกเลข PCAR-YYYYMM-XXXX ให้ใบงาน (หากมีเลขอยู่แล้วจะคงเลขเดิม เพื่อรองรับการ Re-activate)
     *
     * @param  array<string, mixed>  $attributes  ฟิลด์อื่นที่ต้องบันทึกพร้อมกัน
     */
    public function assignPcarNumber(HelpdeskCase $ticket, array $attributes = []): HelpdeskCase
    {
        if ($ticket->pcar_no) {
            $ticket->update($attributes);

            return $ticket;
        }

        return $this->retryOnDuplicate(function () use ($ticket, $attributes): HelpdeskCase {
            $ticket->update([
                ...$attributes,
                'pcar_no' => $this->next('pcar_no', self::PCAR_PREFIX),
            ]);

            return $ticket;
        });
    }

    /**
     * คำนวณเลขถัดไปของเดือนปัจจุบัน (เขตเวลา Asia/Bangkok ตาม config ของแอป)
     */
    public function next(string $column, string $prefix): string
    {
        $monthPrefix = $prefix.'-'.now()->format('Ym').'-';

        $last = HelpdeskCase::where($column, 'like', $monthPrefix.'%')
            ->orderBy($column, 'desc')
            ->value($column);

        $nextNumber = $last ? ((int) substr($last, -4)) + 1 : 1;

        return $monthPrefix.str_pad((string) $nextNumber, 4, '0', STR_PAD_LEFT);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function retryOnDuplicate(callable $callback): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $callback();
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= self::MAX_ATTEMPTS) {
                    throw $e;
                }

                usleep(random_int(10_000, 50_000));
            }
        }
    }
}
