<?php

namespace App\Services\Payment;

use App\Models\DirectAppointmentPayment;
use Illuminate\Support\Facades\Log;

/**
 * One rule for a reference_id that was already used on the same booking + payment type, shared by
 * SendPaymentLinksRequest (validation) and sendPaymentLinks() (the insert):
 *
 *  - earlier payment is `paid`  -> reject (a paid payment is never replaced, whatever its date);
 *  - earlier payment is anything else (pending, reversed, refunded, failed), on any date -> accept: the
 *    earlier row is marked failed with the note "updated by new tech payment", then the new row is inserted.
 *
 * The earlier row's reference_id is also tagged ("<ref>-old-<id>", original kept in the note), because
 * direct_appointment_payments has a unique index on (book_id, payment_type, reference_id): with the old
 * value left in place the new insert would be rejected. It also means gateway callbacks for this reference
 * only ever match the new row.
 */
class DuplicatePaymentReference
{
    public const NOTE = 'updated by new tech payment';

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
     * Marks every earlier, non-paid row with this exact (book_id, payment_type, reference_id) as failed, adds
     * the note, and tags its reference_id so the new payment can take the reference. Paid rows are never
     * touched. Call inside the same DB transaction as the insert, so a failed insert rolls this back too.
     *
     * @return int  how many rows were superseded
     */
    public static function supersedeUnpaid(string $bookId, string $paymentType, string $referenceId): int
    {
        $rows = DirectAppointmentPayment::where('book_id', $bookId)
            ->where('payment_type', $paymentType)
            ->where('reference_id', $referenceId)
            ->where('status', '!=', 'paid')
            ->lockForUpdate()
            ->get();

        foreach ($rows as $row) {
            $previousStatus = $row->status;
            $existingNote = trim((string) $row->verification_note);

            $row->status = 'failed';
            $row->reference_id = "{$referenceId}-old-{$row->id}";
            $row->verification_note = trim(
                self::NOTE . " (original reference: {$referenceId}, previous status: {$previousStatus})"
                . ($existingNote !== '' ? " | {$existingNote}" : '')
            );
            $row->save();
        }

        if ($rows->isNotEmpty()) {
            Log::info('Earlier unpaid payment(s) marked failed: replaced by a new tech payment with the same reference', [
                'payment_ids' => $rows->pluck('id')->all(),
                'book_id' => $bookId,
                'payment_type' => $paymentType,
                'reference_id' => $referenceId,
            ]);
        }

        return $rows->count();
    }
}
