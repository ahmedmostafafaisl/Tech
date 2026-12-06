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

        $paymentType = DuplicatePaymentReference::normalizeType($validated['payment_type']);
        // ClickPay is stored as payment_type "E-Commerce"; accept the gateway's own name too.
        if ($paymentType === 'CLICKPAY') {
            $paymentType = 'E-Commerce';
        }
        $referenceId = isset($validated['reference_id']) ? trim($validated['reference_id']) : null;
        $gatewayId = isset($validated['payment_id']) ? trim($validated['payment_id']) : null;

        $serviceClass = self::SERVICES[$paymentType] ?? null;

        if (! $serviceClass) {
            return response()->json([
                'status' => false,
                'message' => "Payment type '{$validated['payment_type']}' cannot be synced: supported types are TABBY, TAMARA, E-COMMERCE, ALINMAPAY, NEARPAY.",
            ], 422);
        }

        // ── 1) Locate the payment ────────────────────────────────────────────
        $matches = $this->findPayments($paymentType, $referenceId, $gatewayId);

        if ($matches->isEmpty()) {
            return response()->json([
                'status' => false,
                'message' => 'No local payment found for the given payment_type / reference_id / payment_id.',
            ], 404);
        }

        if ($matches->count() > 1) {
            return response()->json([
                'status' => false,
                'message' => 'More than one payment matches these values — send both reference_id and payment_id to identify one.',
                'matches' => $matches->map->only(['id', 'book_id', 'reference_id', 'payment_id', 'status'])->values(),
            ], 409);
        }

        /** @var DirectAppointmentPayment $payment */
        $payment = $matches->first();

        // ── 2) Attach the gateway id when the row doesn't have one yet ──────────
        if ($gatewayId) {
            $attach = $this->attachGatewayId($payment, $gatewayId, $paymentType);

            if ($attach !== null) {
                return $attach;
            }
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
    private function findPayments(string $paymentType, ?string $referenceId, ?string $gatewayId)
    {
        if ($referenceId) {
            $byReference = DirectAppointmentPayment::where('payment_type', $paymentType)
                ->where('reference_id', $referenceId)
                ->orderByDesc('id')
                ->get();

            if ($byReference->isNotEmpty()) {
                return $byReference;
            }
        }

        if ($gatewayId) {
            return DirectAppointmentPayment::where('payment_type', $paymentType)
                ->where(function ($q) use ($gatewayId, $paymentType) {
                    $q->where('payment_id', $gatewayId);

                    // AlinmaPay keeps its per-attempt order id separately (see AlinmaPayPaymentSyncService).
                    if ($paymentType === 'ALINMAPAY') {
                        $q->orWhere('gateway_order_id', $gatewayId);
                    }
                })
                ->orderByDesc('id')
                ->get();
        }

        return collect();
    }

    /**
     * Saves the given gateway id on the payment when it has none. Refuses (409) when the payment already holds
     * a different one, or when another payment already holds this one — a single gateway transaction must
     * never be able to settle two payments. Returns null when it is fine to continue.
     */
    private function attachGatewayId(DirectAppointmentPayment $payment, string $gatewayId, string $paymentType): ?JsonResponse
    {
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

        return DB::transaction(function () use ($payment, $gatewayId, $paymentType) {
            $usedElsewhere = DirectAppointmentPayment::where('payment_type', $paymentType)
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
