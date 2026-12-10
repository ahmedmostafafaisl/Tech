<?php

namespace App\Http\Controllers\Api\Support;

use App\Http\Controllers\Controller;
use App\Models\AppointmentTransaction;
use App\Models\AppointmentTransactionLine;
use App\Models\AppointmentTransactionSerial;
use App\Models\DirectAppointment;
use App\Services\Logs\UserLogService;
use App\Services\Serials\PermanentlyTransmittedSerials;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Support panel — a direct appointment's serials. Serials belong to the appointment's transaction lines
 * (appointment_transactions -> appointment_transaction_lines -> appointment_transaction_serials).
 *
 * Adding or changing a serial applies the same reuse rule as send-payment-links / complete-appointment
 * (PermanentlyTransmittedSerials): a serial already used on another booking is refused with 409 unless
 * "force": true is sent.
 */
class SupportSerialController extends Controller
{
    public function __construct(private readonly UserLogService $userLog) {}

    /** GET /support/direct-appointments/{id}/serials — every transaction line with its serials. */
    public function index(int $id): JsonResponse
    {
        $appointment = DirectAppointment::find($id);

        if (! $appointment) {
            return response()->json(['status' => false, 'message' => 'Direct appointment not found.'], 404);
        }

        $transaction = $this->transactionFor($appointment);

        return response()->json([
            'status' => true,
            'data' => [
                'book_id' => $appointment->book_id,
                'transaction_id' => $transaction?->id,
                'lines' => $transaction?->lines()->with('serials')->get() ?? [],
            ],
        ]);
    }

    /** POST /support/direct-appointments/{id}/lines/{lineId}/serials { serial, force? } */
    public function store(Request $request, int $id, int $lineId): JsonResponse
    {
        $validated = $request->validate([
            'serial' => 'required|string|max:255',
            'force'  => 'sometimes|boolean',
        ]);

        [$appointment, $line] = $this->appointmentAndLine($id, $lineId);

        if (! $line) {
            return response()->json(['status' => false, 'message' => 'Line not found on this appointment.'], 404);
        }

        $serial = trim($validated['serial']);

        if ($conflict = $this->reuseConflict($appointment, $line, $serial, $request->boolean('force'))) {
            return $conflict;
        }

        try {
            $created = AppointmentTransactionSerial::create([
                'appointment_transaction_line_id' => $line->id,
                'sales_line_rec_id' => $line->sales_line_rec_id,
                'item_number' => $line->item_number,
                'serial' => $serial,
            ]);
        } catch (QueryException $e) {
            if ((int) $e->getCode() === 23000) {
                return response()->json(['status' => false, 'message' => "Serial '{$serial}' is already on this sales line."], 409);
            }

            throw $e;
        }

        $this->log('support_add_serial', 'Support added a serial', 'إضافة سيريال من الدعم', [
            'appointment_id' => $appointment->id,
            'book_id' => $appointment->book_id,
            'line_id' => $line->id,
            'serial' => $serial,
            'forced' => $request->boolean('force'),
        ]);

        return response()->json(['status' => true, 'message' => 'Serial added.', 'data' => $created], 201);
    }

    /** PUT /support/direct-appointments/{id}/serials/{serialId} { serial, force? } */
    public function update(Request $request, int $id, int $serialId): JsonResponse
    {
        $validated = $request->validate([
            'serial' => 'required|string|max:255',
            'force'  => 'sometimes|boolean',
        ]);

        $appointment = DirectAppointment::find($id);
        $record = $appointment ? $this->serialFor($appointment, $serialId) : null;

        if (! $record) {
            return response()->json(['status' => false, 'message' => 'Serial not found on this appointment.'], 404);
        }

        $serial = trim($validated['serial']);
        $line = $record->line ?? AppointmentTransactionLine::find($record->appointment_transaction_line_id);

        if ($conflict = $this->reuseConflict($appointment, $line, $serial, $request->boolean('force'))) {
            return $conflict;
        }

        $before = $record->serial;

        try {
            $record->update(['serial' => $serial]);
        } catch (QueryException $e) {
            if ((int) $e->getCode() === 23000) {
                return response()->json(['status' => false, 'message' => "Serial '{$serial}' is already on this sales line."], 409);
            }

            throw $e;
        }

        $this->log('support_update_serial', 'Support changed a serial', 'تعديل سيريال من الدعم', [
            'appointment_id' => $appointment->id,
            'book_id' => $appointment->book_id,
            'serial_id' => $record->id,
            'before' => $before,
            'after' => $serial,
            'forced' => $request->boolean('force'),
        ]);

        return response()->json(['status' => true, 'message' => 'Serial updated.', 'data' => $record->fresh()]);
    }

    /** DELETE /support/direct-appointments/{id}/serials/{serialId} */
    public function destroy(int $id, int $serialId): JsonResponse
    {
        $appointment = DirectAppointment::find($id);
        $record = $appointment ? $this->serialFor($appointment, $serialId) : null;

        if (! $record) {
            return response()->json(['status' => false, 'message' => 'Serial not found on this appointment.'], 404);
        }

        $snapshot = $record->toArray();
        $record->delete();

        $this->log('support_delete_serial', 'Support removed a serial', 'حذف سيريال من الدعم', [
            'appointment_id' => $appointment->id,
            'book_id' => $appointment->book_id,
            'serial' => $snapshot,
        ]);

        return response()->json(['status' => true, 'message' => 'Serial removed.']);
    }

    private function transactionFor(DirectAppointment $appointment): ?AppointmentTransaction
    {
        return AppointmentTransaction::where('book_id', $appointment->book_id)->latest()->first();
    }

    /** @return array{0: ?DirectAppointment, 1: ?AppointmentTransactionLine} */
    private function appointmentAndLine(int $id, int $lineId): array
    {
        $appointment = DirectAppointment::find($id);
        $transaction = $appointment ? $this->transactionFor($appointment) : null;

        return [$appointment, $transaction?->lines()->whereKey($lineId)->first()];
    }

    private function serialFor(DirectAppointment $appointment, int $serialId): ?AppointmentTransactionSerial
    {
        $transaction = $this->transactionFor($appointment);

        if (! $transaction) {
            return null;
        }

        return AppointmentTransactionSerial::whereKey($serialId)
            ->whereIn('appointment_transaction_line_id', $transaction->lines()->pluck('id'))
            ->first();
    }

    /** 409 when the serial is already used on another booking (same rule as the technician flows). */
    private function reuseConflict(DirectAppointment $appointment, ?AppointmentTransactionLine $line, string $serial, bool $force): ?JsonResponse
    {
        if ($force || ! $line || ! $line->item_number) {
            return null;
        }

        $itemNumber = strtolower(trim($line->item_number));
        $reserved = PermanentlyTransmittedSerials::reservedBookIdsByItem((string) $appointment->book_id, [$itemNumber]);
        $usedOn = ($reserved[$itemNumber] ?? [])[PermanentlyTransmittedSerials::cleanSerial($serial)] ?? null;

        if ($usedOn === null) {
            return null;
        }

        return response()->json([
            'status' => false,
            'message' => "Serial '{$serial}' is already used on booking {$usedOn}. Send \"force\": true to use it anyway.",
            'used_on_book_id' => $usedOn,
        ], 409);
    }

    private function log(string $action, string $en, string $ar, array $body): void
    {
        try {
            $this->userLog->create(action: $action, descriptionEn: $en, descriptionAr: $ar, body: $body, userId: Auth::id());
        } catch (\Throwable) {
            // logging must never block the action
        }
    }
}
