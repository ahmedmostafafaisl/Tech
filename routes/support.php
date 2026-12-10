<?php

/*
|--------------------------------------------------------------------------
| Support routes — /api/support/*
|--------------------------------------------------------------------------
| Registered in RouteServiceProvider with: api, auth:sanctum, role:support|super_admin.
| The "support" role has the same permissions as super_admin (migration 2026_12_10_120000_create_support_role).
| Every change made here is written to user_logs.
*/

use App\Http\Controllers\Api\DY365\DyController;
use App\Http\Controllers\Api\Payment\DirectAppointmentPaymentController;
use App\Http\Controllers\Api\Payment\PaymentSyncController;
use App\Http\Controllers\Api\Support\SupportDirectAppointmentController;
use App\Http\Controllers\Api\Support\SupportInvoiceController;
use App\Http\Controllers\Api\Settings\DefaultOtpAllowlistController;
use App\Http\Controllers\Api\Settings\DefaultOtpSettingsController;
use App\Http\Controllers\Api\Support\SupportAuthController;
use App\Http\Controllers\Api\Support\SupportPaymentAndLineController;
use App\Http\Controllers\Api\Support\SupportSerialController;
use App\Http\Controllers\Api\Support\SupportSettingsController;
use App\Http\Controllers\Api\Support\SupportSupervisorController;
use App\Http\Controllers\Api\Support\SupportTechnicianController;
use Illuminate\Support\Facades\Route;

// ── Session (login itself is public — see RouteServiceProvider: POST /api/support/login) ──
Route::get('/me', [SupportAuthController::class, 'me'])->name('me');
Route::post('/logout', [SupportAuthController::class, 'logout'])->name('logout');

// ── Direct appointments ────────────────────────────────────────────────────────
Route::prefix('direct-appointments')->name('direct-appointments.')->group(function () {
    Route::get('/', [SupportDirectAppointmentController::class, 'index'])->name('index');
    Route::get('/{id}', [SupportDirectAppointmentController::class, 'show'])->whereNumber('id')->name('show');
    Route::put('/{id}', [SupportDirectAppointmentController::class, 'update'])->whereNumber('id')->name('update');
    Route::delete('/{id}', [SupportDirectAppointmentController::class, 'destroy'])->whereNumber('id')->name('destroy');

    // Send to DY365 again / check first why it can't be sent
    Route::post('/{id}/resend-completion', [SupportDirectAppointmentController::class, 'resendCompletion'])->whereNumber('id')->name('resend-completion');
    Route::get('/{id}/eligibility', [SupportDirectAppointmentController::class, 'eligibility'])->whereNumber('id')->name('eligibility');

    // Payments and lines
    Route::post('/{id}/payments', [SupportPaymentAndLineController::class, 'storePayment'])->whereNumber('id')->name('payments.store');
    Route::put('/{id}/lines/{lineId}', [SupportPaymentAndLineController::class, 'updateLine'])->whereNumber(['id', 'lineId'])->name('lines.update');

    // Serials (on the appointment's transaction lines)
    Route::get('/{id}/serials', [SupportSerialController::class, 'index'])->whereNumber('id')->name('serials.index');
    Route::post('/{id}/lines/{lineId}/serials', [SupportSerialController::class, 'store'])->whereNumber(['id', 'lineId'])->name('serials.store');
    Route::put('/{id}/serials/{serialId}', [SupportSerialController::class, 'update'])->whereNumber(['id', 'serialId'])->name('serials.update');
    Route::delete('/{id}/serials/{serialId}', [SupportSerialController::class, 'destroy'])->whereNumber(['id', 'serialId'])->name('serials.destroy');

    // Stuck completion / cooldown
    Route::post('/{id}/unblock', [SupportDirectAppointmentController::class, 'unblock'])->whereNumber('id')->name('unblock');
    Route::post('/{id}/clear-cooldown', [SupportDirectAppointmentController::class, 'clearCooldown'])->whereNumber('id')->name('clear-cooldown');

    // Re-send to DY365 / the customer
    Route::post('/{id}/resend-attachments', [SupportDirectAppointmentController::class, 'resendAttachments'])->whereNumber('id')->name('resend-attachments');
    Route::post('/{id}/resend-invoice', [SupportDirectAppointmentController::class, 'resendInvoice'])->whereNumber('id')->name('resend-invoice');

    // Logs: who changed what, technician actions, DY365 requests/responses
    Route::get('/{id}/logs', [SupportDirectAppointmentController::class, 'logs'])->whereNumber('id')->name('logs');

    // Invoice
    Route::get('/{id}/invoice', [SupportInvoiceController::class, 'show'])->whereNumber('id')->name('invoice.show');
    Route::post('/{id}/invoice/regenerate', [SupportInvoiceController::class, 'regenerate'])->whereNumber('id')->name('invoice.regenerate');
});

// ── Payments ───────────────────────────────────────────────────────────────────
// Edit any field of a payment (existing endpoint, same validation and 409 on a duplicate reference).
Route::put('/payments/{directAppointmentPayment}', [DirectAppointmentPaymentController::class, 'update'])->name('payments.update');
// Re-check a gateway payment (Tabby, Tamara, ClickPay, AlinmaPay, NearPay).
Route::post('/payments/sync', [PaymentSyncController::class, 'sync'])->name('payments.sync');

// DY365 payment links (Tabby / Tamara / AlinmaPay) and their status — filters: payment_method, status,
// book_id, phone, dy_reference_id, payment_reference_id, date_from/date_to, search, page/per_page.
Route::get('/payment-links', [DyController::class, 'listPaymentLinks'])->name('payment-links.index');

// ── Settings ───────────────────────────────────────────────────────────────────
Route::prefix('settings')->name('settings.')->group(function () {
    Route::get('/', [SupportSettingsController::class, 'index'])->name('index');
    Route::put('/appointment-cooldown', [SupportSettingsController::class, 'updateCooldown'])->name('cooldown');
    Route::put('/update-version', [SupportSettingsController::class, 'updateVersion'])->name('update-version');

    // Default OTP (same controllers as /settings/otp-default)
    Route::get('/otp-default', [DefaultOtpSettingsController::class, 'show'])->name('otp.show');
    Route::put('/otp-default/switch', [DefaultOtpSettingsController::class, 'updateSwitch'])->name('otp.switch');
    Route::put('/otp-default/code', [DefaultOtpSettingsController::class, 'updateCode'])->name('otp.code');
    Route::post('/otp-default/phones', [DefaultOtpAllowlistController::class, 'store'])->name('otp.phones.add');
    Route::delete('/otp-default/phones', [DefaultOtpSettingsController::class, 'removePhones'])->name('otp.phones.remove');
    Route::put('/otp-default/apply-to-all', [DefaultOtpSettingsController::class, 'updateApplyToAll'])->name('otp.apply-to-all');
});

// ── Supervisors and their teams ────────────────────────────────────────────────
Route::prefix('supervisors')->name('supervisors.')->group(function () {
    // Supervisor-panel thresholds for Needs Attention / alerts
    Route::get('/alert-settings', [\App\Http\Controllers\Api\Support\SupportSupervisorPanelController::class, 'alertSettings'])->name('alert-settings.show');
    Route::put('/alert-settings', [\App\Http\Controllers\Api\Support\SupportSupervisorPanelController::class, 'updateAlertSettings'])->name('alert-settings.update');

    // Supervisor default OTP (separate from the technicians' default OTP)
    Route::get('/default-otp', [SupportSupervisorController::class, 'defaultOtp'])->name('default-otp.show');
    Route::put('/default-otp', [SupportSupervisorController::class, 'updateDefaultOtp'])->name('default-otp.update');

    Route::get('/', [SupportSupervisorController::class, 'index'])->name('index');
    // Creating a user and giving it the supervisor role: super_admin only.
    Route::post('/', [SupportSupervisorController::class, 'store'])->middleware('role:super_admin')->name('store');
    Route::post('/with-team', [SupportSupervisorController::class, 'storeWithTeam'])->middleware('role:super_admin')->name('store-with-team');
    Route::put('/{id}', [SupportSupervisorController::class, 'update'])->whereNumber('id')->name('update');

    // Team: identifiers may be a phone, personnel number or DY365 RecId
    Route::get('/{id}/technicians', [SupportSupervisorController::class, 'team'])->whereNumber('id')->name('team');
    Route::post('/{id}/technicians', [SupportSupervisorController::class, 'assign'])->whereNumber('id')->name('team.assign');
    Route::delete('/{id}/technicians', [SupportSupervisorController::class, 'unassign'])->whereNumber('id')->name('team.unassign');
});

// ── DY365 environments ─────────────────────────────────────────────────────────
Route::get('/environments', [DyController::class, 'getDyEnvironments'])->name('environments.index');
Route::post('/environments/{id}/switch', [DyController::class, 'switchDyEnvironment'])->whereNumber('id')->name('environments.switch');

// ── Technicians ────────────────────────────────────────────────────────────────
Route::prefix('technicians')->name('technicians.')->group(function () {
    Route::get('/', [SupportTechnicianController::class, 'index'])->name('index');
    Route::get('/dynamics', [SupportTechnicianController::class, 'dynamics'])->name('dynamics');
    Route::post('/sync', [SupportTechnicianController::class, 'syncAll'])->name('sync-all');
    Route::post('/{techId}/sync', [SupportTechnicianController::class, 'syncOne'])->name('sync-one');
});

// Supervisors' private notes on a technician (visible to the author, Support and super_admin only)
Route::get('/technicians/{technicianId}/supervisor-notes', [\App\Http\Controllers\Api\Support\SupportSupervisorPanelController::class, 'technicianNotes'])->whereNumber('technicianId')->name('technicians.supervisor-notes');

// Supervisor support tickets: queue, assign, work, reply; response-time metrics
Route::prefix('tickets')->name('tickets.')->group(function () {
    Route::get('/', [\App\Http\Controllers\Api\Support\SupportTicketController::class, 'index'])->name('index');
    Route::get('/metrics', [\App\Http\Controllers\Api\Support\SupportTicketController::class, 'metrics'])->name('metrics');
    Route::get('/{ticketId}', [\App\Http\Controllers\Api\Support\SupportTicketController::class, 'show'])->whereNumber('ticketId')->name('show');
    Route::post('/{ticketId}/assign', [\App\Http\Controllers\Api\Support\SupportTicketController::class, 'assign'])->whereNumber('ticketId')->name('assign');
    Route::post('/{ticketId}/status', [\App\Http\Controllers\Api\Support\SupportTicketController::class, 'status'])->whereNumber('ticketId')->name('status');
    Route::post('/{ticketId}/messages', [\App\Http\Controllers\Api\Support\SupportTicketController::class, 'reply'])->whereNumber('ticketId')->name('reply');
});
