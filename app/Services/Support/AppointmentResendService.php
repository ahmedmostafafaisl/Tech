<?php

namespace App\Services\Support;

use App\Exceptions\ActionRefusedException;
use App\Jobs\SendInvoiceWhatsAppMessageJob;
use App\Models\DirectAppointment;
use App\Models\Setting;
use App\Services\Dynamics\DynamicsAttachmentPayloadService;

/**
 * Re-sending an appointment's attachments to DY365 and its invoice to the customer. Shared by the Support panel
 * and the supervisor panel so both run exactly the same steps (moved here from SupportDirectAppointmentController).
 */
class AppointmentResendService
{
    public function __construct(private readonly DynamicsAttachmentPayloadService $attachments) {}

    /** Queues the attachments for DY365 again; $rebuild rebuilds them from the completion form first. */
    public function resendAttachments(DirectAppointment $appointment, bool $rebuild = false): mixed
    {
        if ($appointment->dy_attachment_status === 'sending') {
            throw new ActionRefusedException('Attachments are being sent right now.', 409);
        }

        // The background command skips an appointment marked done; a resend must be able to send it again.
        if ($appointment->dy_attachment_status === 'done') {
            $appointment->update(['dy_attachment_status' => 'queued']);
        }

        try {
            return $rebuild
                ? $this->attachments->rebuildAndQueueFromCompleteForm($appointment->fresh())
                : $this->attachments->resendByAppointment($appointment->fresh());
        } catch (ActionRefusedException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ActionRefusedException($e->getMessage(), 422);
        }
    }

    /** Queues the invoice WhatsApp message (same job as /invoice/send-link). */
    public function resendInvoice(DirectAppointment $appointment, string $phone): void
    {
        if (! Setting::isActive('new_invoice_whatsapp_active', true)) {
            throw new ActionRefusedException('Sending invoices via WhatsApp is currently disabled (new_invoice_whatsapp_active).', 503);
        }

        SendInvoiceWhatsAppMessageJob::dispatch((string) $appointment->book_id, $phone);
    }
}
