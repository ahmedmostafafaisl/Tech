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
use App\Http\Controllers\Api\Support\SupportPaymentAndLineController;
use App\Http\Controllers\Api\Support\SupportTechnicianController;
use Illuminate\Support\Facades\Route;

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

    // Invoice
    Route::get('/{id}/invoice', [SupportInvoiceController::class, 'show'])->whereNumber('id')->name('invoice.show');
    Route::post('/{id}/invoice/regenerate', [SupportInvoiceController::class, 'regenerate'])->whereNumber('id')->name('invoice.regenerate');
});

// ── Payments ───────────────────────────────────────────────────────────────────
// Edit any field of a payment (existing endpoint, same validation and 409 on a duplicate reference).
Route::put('/payments/{directAppointmentPayment}', [DirectAppointmentPaymentController::class, 'update'])->name('payments.update');
// Re-check a gateway payment (Tabby, Tamara, ClickPay, AlinmaPay, NearPay).
Route::post('/payments/sync', [PaymentSyncController::class, 'sync'])->name('payments.sync');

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
