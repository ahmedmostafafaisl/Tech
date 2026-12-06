<?php

namespace App\Services\Payment;

use App\Models\DirectAppointmentPayment;
use App\Models\DirectAppointmentPaymentArchive;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * One rule for a reference_id that was already used on the same booking + payment type, shared by
 * SendPaymentLinksRequest (validation) and sendPaymentLinks() (the insert):
 *
 *  - earlier payment is `paid`  -> reject (a paid payment is never replaced, whatever its date);
 *  - earlier payment is anything else (pending, reversed, refunded, failed), on any date -> accept: the
 *    earlier row is moved to direct_appointment_payment_archives, then the new row is inserted.
 *
 * Moving (not keeping) the earlier row is required, not just tidy: direct_appointment_payments has a unique
 * index on (book_id, payment_type, reference_id), so the new insert would fail while the old row is there.
 */
class DuplicatePaymentReference
{
    /** Same mapping sendPaymentLinks() applies before storing, so both sides compare the stored value. */
    public static function normalizeType(?string $rawType): string
    {
        $typeUpper = strtoupper(trim((string) $rawType));

        return match ($typeUpper) {
            'TABBY', 'TABI' => 'TABI',
            'E-COMMERCE', 'ECOMMERCE' => 'E-Commerce',
            'ALINMAPAY', 'ALINMA PAY', 'ALINMA_PAY' => 'ALINMAPAY',
            default => $typeUpper,
        };
    }

    /** The earlier PAID payment that blocks this reference, or null when the reference may be (re)used. */
    public static function findPaidConflict(string $bookId, string $paymentType, string $referenceId): ?DirectAppointmentPayment
    {
        return DirectAppointmentPayment::where('book_id', $bookId)
            ->where('payment_type', $paymentType)
            ->where('reference_id', $referenceId)
            ->where('status', 'paid')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Moves every earlier, non-paid row with this exact (book_id, payment_type, reference_id) to the archive
     * table and deletes it from the live table. Paid rows are never touched. Call inside the same DB
     * transaction as the insert that replaces them, so a failed insert rolls the move back too.
     *
     * @return int  how many rows were archived
     */
    public static function archiveUnpaid(
        string $bookId,
        string $paymentType,
        string $referenceId,
        ?string $techId = null,
        ?int $userId = null
    ): int {
        $rows = DirectAppointmentPayment::where('book_id', $bookId)
            ->where('payment_type', $paymentType)
            ->where('reference_id', $referenceId)
            ->where('status', '!=', 'paid')
            ->lockForUpdate()
            ->get();

        if ($rows->isEmpty()) {
            return 0;
        }

        $now = now();

        DB::transaction(function () use ($rows, $techId, $userId, $now) {
            foreach ($rows as $row) {
                DirectAppointmentPaymentArchive::create([
                    'original_id' => $row->id,
                    'direct_appointment_id' => $row->direct_appointment_id,
                    'sales_order_id' => $row->sales_order_id,
                    'book_id' => $row->book_id,
                    'price' => $row->price,
                    'status' => $row->status,
                    'verification_note' => $row->verification_note,
                    'payment_type' => $row->payment_type,
                    'phone' => $row->phone,
                    'reference_id' => $row->reference_id,
                    'gateway_order_id' => $row->gateway_order_id,
                    'payment_id' => $row->payment_id,
                    'retrieval_reference_number' => $row->retrieval_reference_number,
                    'original_created_at' => $row->created_at,
                    'original_updated_at' => $row->updated_at,
                    'archived_reason' => 'replaced_by_new_payment_same_reference',
                    'archived_by_tech_id' => $techId,
                    'archived_by_user_id' => $userId,
                    'archived_at' => $now,
                ]);

                $row->delete();
            }
        });

        Log::info('Archived unpaid payment(s) replaced by a new payment with the same reference', [
            'archived_ids' => $rows->pluck('id')->all(),
            'statuses' => $rows->pluck('status')->all(),
            'tech_id' => $techId,
            'user_id' => $userId,
        ]);

        return $rows->count();
    }
}
