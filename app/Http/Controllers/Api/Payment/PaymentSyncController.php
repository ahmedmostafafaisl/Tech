<?php

namespace App\Http\Controllers\Api\Payment;

use App\Http\Controllers\Controller;
use App\Http\Requests\Payment\SyncPaymentRequest;
use App\Models\DirectAppointmentPayment;
use App\Services\Payment\AlinmaPayPaymentSyncService;
use App\Services\Payment\ClickPayPaymentSyncService;
use App\Services\Payment\DuplicatePaymentReference;
use App\Services\Payment\NearPayPaymentSyncService;
use App\Services\Payment\TabbyPaymentSyncService;
use App\Services\Payment\TamaraPaymentSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * One endpoint to re-check any gateway payment: POST /integration/payments/sync
 * { payment_type, reference_id, payment_id }.
 *
 * It only locates the direct_appointment_payments row and hands it to that gateway's existing sync service
 * (the same services the gateway-specific sync-payment-status routes and callbacks use), so the paid/failed
 * decision, DY365 follow-up and appointment updates are exactly what that gateway already does.
 */
class PaymentSyncController extends Controller
{
    /** Normalised payment_type => sync service class. CASH / POS / TRNS have no gateway to ask. */
    private const SERVICES = [
        'TABI' => TabbyPaymentSyncService::class,
        'TAMARA' => TamaraPaymentSyncService::class,
        'E-Commerce' => ClickPayPaymentSyncService::class,
        'ALINMAPAY' => AlinmaPayPaymentSyncService::class,
        'NEARPAY' => NearPayPaymentSyncService::class,
    ];

    public function sync(SyncPaymentRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $referenceId = isset($validated['reference_id']) ? trim($validated['reference_id']) : null;
        $gatewayId = isset($validated['payment_id']) ? trim($validated['payment_id']) : null;
        $requestedType = isset($validated['payment_type']) && trim($validated['payment_type']) !== ''
            ? self::serviceType($validated['payment_type'])
            : null;

        // ── 1) Locate the payment — by reference_id / payment_id, whatever its type ──
        $matches = $this->findPayments($referenceId, $gatewayId);

        if ($matches->isEmpty()) {
            return response()->json([
                'status' => false,
                'message' => 'No local payment found for the given reference_id / payment_id.',
            ], 404);
        }

        // payment_type is validated against what is saved on direct_appointment_payments: when sent, it must be
        // the stored type of the matched payment (TABBY = TABI, CLICKPAY = E-Commerce, any case).
        if ($requestedType !== null) {
            $sameType = $matches->filter(fn(DirectAppointmentPayment $p) => self::serviceType($p->payment_type) === $requestedType);

            if ($sameType->isEmpty()) {
                $stored = $matches->pluck('payment_type')->unique()->values();

                return response()->json([
                    'status' => false,
                    'message' => "payment_type '{$validated['payment_type']}' does not match the saved payment type ({$stored->implode(', ')}).",
                    'errors' => ['payment_type' => ["The saved payment type is {$stored->implode(', ')}."]],
                    'saved_payment_type' => $stored->count() === 1 ? $stored->first() : $stored,
                ], 422);
            }

            $matches = $sameType->values();
        }

        if ($matches->count() > 1) {
            return response()->json([
                'status' => false,
                'message' => 'More than one payment matches these values — send both reference_id and payment_id (or payment_type) to identify one.',
                'matches' => $matches->map->only(['id', 'book_id', 'payment_type', 'reference_id', 'payment_id', 'status'])->values(),
            ], 409);
        }

        return $this->syncPayment($matches->first(), $gatewayId);
    }

    /**
     * Syncs one located payment with its gateway, using the payment_type saved on the row. Also used by the
     * supervisor panel (POST /api/supervisor/payments/{id}/sync), which checks team ownership first.
     * $gatewayId, when given, is first attached to the row (same rules as the public endpoint).
     */
    public function syncPayment(DirectAppointmentPayment $payment, ?string $gatewayId = null): JsonResponse
    {
        $paymentType = self::serviceType($payment->payment_type);
        $serviceClass = self::SERVICES[$paymentType] ?? null;

        if (! $serviceClass) {
            return response()->json([
                'status' => false,
                'message' => "This payment's saved type '{$payment->payment_type}' cannot be synced: supported types are TABBY, TAMARA, E-COMMERCE, ALINMAPAY, NEARPAY.",
                'saved_payment_type' => $payment->payment_type,
            ], 422);
        }

        // ── 2) Attach the gateway id when the row doesn't have one yet ──────────
        if ($gatewayId) {
            // NearPay: linking a terminal transaction to a payment is what lets it settle that payment, so —
            // as in NearPayPaymentController::confirm() — only the payment's own technician (or an admin) may
            // link a NEW transaction id. Re-syncing an already linked payment stays open: the verdict always
            // comes from NearPay itself.
            if ($paymentType === 'NEARPAY'
                && trim((string) $payment->payment_id) !== $gatewayId
                && ! $this->mayLinkNearPayTransaction($payment)) {
                Log::warning('Unified payment sync: NearPay transaction link refused — not the payment\'s technician.', [
                    'payment_row_id' => $payment->id,
                    'reference_id' => $payment->reference_id,
                    'attempted_payment_id' => $gatewayId,
                    'by_user_id' => Auth::id(),
                ]);

                return response()->json([
                    'status' => false,
                    'message' => 'Only the technician of this appointment can link a NearPay transaction to it.',
                ], 403);
            }

            $attach = $this->attachGatewayId($payment, $gatewayId, $paymentType);

            if ($attach !== null) {
                return $attach;
            }
        }

        // NearPay can only be checked by its transaction id (NearPayPaymentSyncService throws without one).
        if ($paymentType === 'NEARPAY' && trim((string) $payment->fresh()->payment_id) === '') {
            return response()->json([
                'status' => false,
                'message' => 'This NearPay payment has no transaction id yet — send payment_id (the NearPay transaction id).',
            ], 422);
        }

        // ── 3) Ask the gateway, via that gateway's own sync service ─────────────
        try {
            $result = app($serviceClass)->syncPayment($payment->fresh());
        } catch (\Throwable $e) {
            Log::error('Unified payment sync failed.', [
                'payment_row_id' => $payment->id,
                'payment_type' => $paymentType,
                'reference_id' => $payment->reference_id,
                'payment_id' => $payment->payment_id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Failed to sync payment status.',
                'error' => $e->getMessage(),
            ], 502);
        }

        $payment->refresh();

        return response()->json([
            'status' => true,
            'data' => [
                'id' => $payment->id,
                'book_id' => $payment->book_id,
                'sales_order_id' => $payment->sales_order_id,
                'payment_type' => $payment->payment_type,
                'reference_id' => $payment->reference_id,
                'payment_id' => $payment->payment_id,
                'price' => (float) $payment->price,
                ...$result,
            ],
        ]);
    }

    /** reference_id (with the type) is tried first; payment_id only when no reference was matched. */
    /** Payments matching reference_id (preferred) or the gateway id, of any saved payment_type. */
    private function findPayments(?string $referenceId, ?string $gatewayId)
    {
        if ($referenceId) {
            $byReference = DirectAppointmentPayment::where('reference_id', $referenceId)
                ->orderByDesc('id')
                ->get();

            if ($byReference->isNotEmpty()) {
                return $byReference;
            }
        }

        if ($gatewayId) {
            return DirectAppointmentPayment::where(function ($q) use ($gatewayId) {
                $q->where('payment_id', $gatewayId)
                    // AlinmaPay keeps its per-attempt order id separately (see AlinmaPayPaymentSyncService).
                    ->orWhere(fn($a) => $a->where('payment_type', 'ALINMAPAY')->where('gateway_order_id', $gatewayId));
            })
                ->orderByDesc('id')
                ->get();
        }

        return collect();
    }

    /** A payment type (sent or saved) in the form SERVICES is keyed by. */
    private static function serviceType(?string $type): string
    {
        $normalized = DuplicatePaymentReference::normalizeType($type);

        // ClickPay is stored as payment_type "E-Commerce"; accept the gateway's own name too.
        return $normalized === 'CLICKPAY' ? 'E-Commerce' : $normalized;
    }

    /** The payment's own technician, or an admin / super_admin. */
    private function mayLinkNearPayTransaction(DirectAppointmentPayment $payment): bool
    {
        $user = Auth::user();

        if (! $user) {
            return false;
        }

        if (method_exists($user, 'hasAnyRole') && $user->hasAnyRole(['super_admin', 'admin'])) {
            return true;
        }

        $techId = (string) ($user->tech_id ?? $user->technician_rec_id ?? '');
        $owner = (string) ($payment->directAppointment?->tech_id ?? '');

        return $techId !== '' && $techId === $owner;
    }

    /**
     * Saves the given gateway id on the payment when it has none. Refuses (409) when the payment already holds
     * a different one, or when another payment already holds this one — a single gateway transaction must
     * never be able to settle two payments. Returns null when it is fine to continue.
     */
    private function attachGatewayId(DirectAppointmentPayment $payment, string $gatewayId, string $paymentType): ?JsonResponse
    {
        // Everything below runs on the payment row locked FOR UPDATE (same as NearPay's claimTransaction()),
        // so two concurrent syncs can't both link different ids to it.
        return DB::transaction(function () use ($payment, $gatewayId, $paymentType) {
            $locked = DirectAppointmentPayment::where('id', $payment->id)->lockForUpdate()->first();

            if (! $locked) {
                return response()->json(['status' => false, 'message' => 'Payment not found.'], 404);
            }

            $payment = $locked;
            $current = trim((string) $payment->payment_id);

            if ($current === $gatewayId) {
                return null;
            }

            if ($current !== '') {
                // ClickPay rows may legitimately hold the tran_ref only in reference_id; nothing to attach then.
                if ($paymentType === 'E-Commerce' && $payment->reference_id === $gatewayId) {
                    return null;
                }

                return response()->json([
                    'status' => false,
                    'message' => "This payment is already linked to gateway id '{$current}', not '{$gatewayId}'.",
                ], 409);
            }

            $usedElsewhere = DirectAppointmentPayment::where('payment_type', $payment->payment_type)
                ->where('payment_id', $gatewayId)
                ->where('id', '!=', $payment->id)
                ->lockForUpdate()
                ->first();

            if ($usedElsewhere) {
                return response()->json([
                    'status' => false,
                    'message' => "Gateway id '{$gatewayId}' is already linked to another payment (book {$usedElsewhere->book_id}, reference {$usedElsewhere->reference_id}).",
                ], 409);
            }

            $payment->payment_id = $gatewayId;
            $payment->save();

            Log::info('Unified payment sync: gateway id attached to payment.', [
                'payment_row_id' => $payment->id,
                'payment_type' => $paymentType,
                'reference_id' => $payment->reference_id,
                'payment_id' => $gatewayId,
                'by_user_id' => Auth::id(),
            ]);

            return null;
        });
    }
}
