<?php

/*
|--------------------------------------------------------------------------
| Supervisor routes — /api/supervisor/*
|--------------------------------------------------------------------------
| Registered in RouteServiceProvider with: api, auth:sanctum, role:supervisor, throttle:supervisor-read.
| Login (public, rate limited) is registered there too:
|   POST /api/supervisor/auth/send-otp   { phone }
|   POST /api/supervisor/auth/verify-otp { phone, otp }  -> token
|
| Every route works only inside the supervisor's own team (SupervisorScope -> 404 otherwise).
| Actions that reach DY365, a payment gateway or WhatsApp also use throttle:supervisor-action (20/min).
| Cooldown is deliberately NOT exposed here (no view, clear, reset or bypass).
*/

use App\Http\Controllers\Api\Supervisor\SupervisorAppointmentController;
use App\Http\Controllers\Api\Supervisor\SupervisorAuthController;
use App\Http\Controllers\Api\Supervisor\SupervisorController;
use App\Http\Controllers\Api\Supervisor\SupervisorMonitoringController;
use App\Http\Controllers\Api\Supervisor\SupervisorPaymentController;
use App\Http\Controllers\Api\Supervisor\SupervisorTechnicianManagementController;
use App\Http\Controllers\Api\Supervisor\SupervisorTicketController;
use Illuminate\Support\Facades\Route;

Route::get('/me', [SupervisorAuthController::class, 'me'])->name('me');
Route::post('/logout', [SupervisorAuthController::class, 'logout'])->name('logout');

// ── Team ────────────────────────────────────────────────────────────────────────────
Route::get('/technicians', [SupervisorController::class, 'technicians'])->name('technicians.index');
Route::get('/technicians/dynamics', [SupervisorController::class, 'dynamics'])->middleware('throttle:supervisor-action')->name('technicians.dynamics');
Route::get('/technicians/{technicianId}/transfers', [SupervisorController::class, 'transfers'])->whereNumber('technicianId')->name('technicians.transfers');
Route::get('/schedule', [SupervisorController::class, 'schedule'])->name('schedule');

// ── Technician management (Phase 3) ─────────────────────────────────────────────────
Route::prefix('technicians/{technicianId}')->whereNumber('technicianId')->name('technicians.')->group(function () {
    // status change: reason mandatory; "until" = temporary suspension
    Route::patch('/status', [SupervisorTechnicianManagementController::class, 'updateStatus'])->middleware('throttle:supervisor-action')->name('status');
    Route::get('/status-history', [SupervisorTechnicianManagementController::class, 'statusHistory'])->name('status-history');
    Route::get('/timeline', [SupervisorTechnicianManagementController::class, 'timeline'])->name('timeline');
    Route::get('/notes', [SupervisorTechnicianManagementController::class, 'notes'])->name('notes.index');
    Route::post('/notes', [SupervisorTechnicianManagementController::class, 'storeNote'])->middleware('throttle:supervisor-action')->name('notes.store');
    Route::put('/notes/{noteId}', [SupervisorTechnicianManagementController::class, 'updateNote'])->whereNumber('noteId')->middleware('throttle:supervisor-action')->name('notes.update');
    Route::delete('/notes/{noteId}', [SupervisorTechnicianManagementController::class, 'deleteNote'])->whereNumber('noteId')->middleware('throttle:supervisor-action')->name('notes.destroy');
});
Route::get('/kpis', [SupervisorTechnicianManagementController::class, 'kpis'])->name('kpis');
Route::get('/kpis/export', [SupervisorTechnicianManagementController::class, 'exportKpis'])->middleware('throttle:supervisor-export')->name('kpis.export');
Route::get('/daily-summary', [SupervisorTechnicianManagementController::class, 'dailySummary'])->name('daily-summary');

// ── Direct appointments, diagnostics and safe actions (Phase 1) ──────────────────────
Route::get('/direct-appointments', [SupervisorAppointmentController::class, 'index'])->name('direct-appointments');
Route::get('/direct-appointments/{appointment}', [SupervisorAppointmentController::class, 'show'])->name('direct-appointments.show');
Route::get('/direct-appointments/{appointment}/diagnostics', [SupervisorAppointmentController::class, 'diagnostics'])->middleware('throttle:supervisor-action')->name('direct-appointments.diagnostics');
Route::post('/direct-appointments/{appointment}/retry-completion', [SupervisorAppointmentController::class, 'retryCompletion'])->middleware('throttle:supervisor-action')->name('direct-appointments.retry-completion');
Route::post('/direct-appointments/{appointment}/resend-attachments', [SupervisorAppointmentController::class, 'resendAttachments'])->middleware('throttle:supervisor-action')->name('direct-appointments.resend-attachments');
Route::post('/direct-appointments/{appointment}/resend-invoice', [SupervisorAppointmentController::class, 'resendInvoice'])->middleware('throttle:supervisor-action')->name('direct-appointments.resend-invoice');

// ── Payments: list / search by reference id, view, sync a pending payment ────────────
Route::get('/payments', [SupervisorPaymentController::class, 'index'])->name('payments.index');
Route::get('/payments/{paymentId}', [SupervisorPaymentController::class, 'show'])->whereNumber('paymentId')->name('payments.show');
Route::post('/payments/{paymentId}/sync', [SupervisorPaymentController::class, 'sync'])->whereNumber('paymentId')->middleware('throttle:supervisor-action')->name('payments.sync');

// ── Needs attention and notifications (Phase 2) ──────────────────────────────────────
Route::get('/needs-attention', [SupervisorMonitoringController::class, 'needsAttention'])->name('needs-attention');
Route::get('/notifications', [SupervisorMonitoringController::class, 'notifications'])->name('notifications.index');
Route::post('/notifications/read-all', [SupervisorMonitoringController::class, 'markAllRead'])->name('notifications.read-all');
Route::post('/notifications/{notificationId}/read', [SupervisorMonitoringController::class, 'markRead'])->whereNumber('notificationId')->name('notifications.read');
Route::put('/device', [SupervisorMonitoringController::class, 'registerDevice'])->middleware('throttle:supervisor-action')->name('device');

// ── Support tickets (Phase 4) ────────────────────────────────────────────────────────
Route::get('/tickets', [SupervisorTicketController::class, 'index'])->name('tickets.index');
Route::post('/tickets', [SupervisorTicketController::class, 'store'])->middleware('throttle:supervisor-action')->name('tickets.store');
Route::get('/tickets/{ticketId}', [SupervisorTicketController::class, 'show'])->whereNumber('ticketId')->name('tickets.show');
Route::post('/tickets/{ticketId}/messages', [SupervisorTicketController::class, 'reply'])->whereNumber('ticketId')->middleware('throttle:supervisor-action')->name('tickets.reply');
Route::post('/tickets/{ticketId}/close', [SupervisorTicketController::class, 'close'])->whereNumber('ticketId')->name('tickets.close');
Route::post('/tickets/{ticketId}/reopen', [SupervisorTicketController::class, 'reopen'])->whereNumber('ticketId')->name('tickets.reopen');
