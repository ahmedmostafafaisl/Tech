<?php

namespace App\Http\Controllers\Api\Support;

use App\Http\Controllers\Controller;
use App\Models\DirectAppointment;
use App\Services\DY365\DyService;
use App\Services\Logs\UserLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/**
 * Support panel — a direct appointment's invoice.
 *
 * The invoice's content is not stored here: it is read live from DY365 (getOrCreateInvoiceByBookId) and the
 * PDF (/api/invoice/{book_id}/view) is rendered from it and cached. So an invoice is corrected by correcting
 * the appointment (here or in DY365) and then regenerating, which drops the cached PDF.
 */
class SupportInvoiceController extends Controller
{
    /** Both PDF templates Invoice2Controller may cache under (see its generatePdf()). */
    private const PDF_VIEWS = ['pdf.invoice', 'pdf.invoice-v2'];

    /** GET /support/direct-appointments/{id}/invoice — the invoice data from DY365 plus the PDF links. */
    public function show(int $id, DyService $dyService): JsonResponse
    {
        $appointment = DirectAppointment::find($id);

        if (! $appointment) {
            return response()->json(['status' => false, 'message' => 'Direct appointment not found.'], 404);
        }

        $response = $dyService->getOrCreateInvoiceByBookId(['bookId' => $appointment->book_id]);
        $found = is_array($response) && ! empty($response['Status']) && ! empty($response['Data']);

        return response()->json([
            'status' => $found,
            'message' => $found ? null : 'No invoice returned by DY365 for this booking yet.',
            'data' => [
                'book_id' => $appointment->book_id,
                'view_url' => route('invoice.view', ['id' => $appointment->book_id]),
                'download_url' => route('invoice.download', ['id' => $appointment->book_id]),
                'invoice' => $found ? $response['Data'] : null,
            ],
        ], $found ? 200 : 404);
    }

    /**
     * POST /support/direct-appointments/{id}/invoice/regenerate — drops the cached PDF so the next view is
     * rebuilt from DY365's current data (use after correcting the appointment).
     */
    public function regenerate(int $id, UserLogService $userLog): JsonResponse
    {
        $appointment = DirectAppointment::find($id);

        if (! $appointment) {
            return response()->json(['status' => false, 'message' => 'Direct appointment not found.'], 404);
        }

        foreach (self::PDF_VIEWS as $view) {
            Cache::forget("invoice_pdf:{$appointment->book_id}:{$view}");
        }

        try {
            $userLog->create(
                action: 'support_regenerate_invoice',
                descriptionEn: 'Support regenerated an invoice',
                descriptionAr: 'إعادة إنشاء فاتورة من الدعم',
                body: ['appointment_id' => $appointment->id, 'book_id' => $appointment->book_id],
                userId: Auth::id()
            );
        } catch (\Throwable) {
            // logging must never block the action
        }

        return response()->json([
            'status' => true,
            'message' => 'Invoice cache cleared — the next view is rebuilt from DY365.',
            'data' => ['view_url' => route('invoice.view', ['id' => $appointment->book_id])],
        ]);
    }
}
