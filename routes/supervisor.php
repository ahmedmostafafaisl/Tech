<?php

/*
|--------------------------------------------------------------------------
| Supervisor routes — /api/supervisor/*
|--------------------------------------------------------------------------
| Registered in RouteServiceProvider with: api, auth:sanctum, role:supervisor.
| Login (public, rate limited) is registered there too:
|   POST /api/supervisor/auth/send-otp   { phone }
|   POST /api/supervisor/auth/verify-otp { phone, otp }  -> token
| A supervisor only sees the technicians Support assigned to their team (/api/support/supervisors/...).
*/

use App\Http\Controllers\Api\Supervisor\SupervisorAuthController;
use App\Http\Controllers\Api\Supervisor\SupervisorController;
use App\Http\Controllers\Api\Supervisor\SupervisorPaymentController;
use Illuminate\Support\Facades\Route;

Route::get('/me', [SupervisorAuthController::class, 'me'])->name('me');
Route::post('/logout', [SupervisorAuthController::class, 'logout'])->name('logout');

// Team (as stored here): latest pending OTP, activate / deactivate
Route::get('/technicians', [SupervisorController::class, 'technicians'])->name('technicians.index');
Route::patch('/technicians/{technicianId}/status', [SupervisorController::class, 'updateStatus'])->whereNumber('technicianId')->name('technicians.status');

// Team live from DY365 (and synced into the database)
Route::get('/technicians/dynamics', [SupervisorController::class, 'dynamics'])->name('technicians.dynamics');

// A technician's transfer orders (warehouse <-> technician, technician <-> technician)
Route::get('/technicians/{technicianId}/transfers', [SupervisorController::class, 'transfers'])->whereNumber('technicianId')->name('technicians.transfers');

// The team's DY365 schedule for one day
Route::get('/schedule', [SupervisorController::class, 'schedule'])->name('schedule');

// The team's direct appointments (newest first, paginated, searchable)
Route::get('/direct-appointments', [SupervisorController::class, 'directAppointments'])->name('direct-appointments');
Route::get('/direct-appointments/{appointment}', [SupervisorController::class, 'showDirectAppointment'])->name('direct-appointments.show');

// Direct appointment payments of the team: list / search by reference id, view, sync a pending payment.
Route::get('/payments', [SupervisorPaymentController::class, 'index'])->name('payments.index');
Route::get('/payments/{paymentId}', [SupervisorPaymentController::class, 'show'])->whereNumber('paymentId')->name('payments.show');
Route::post('/payments/{paymentId}/sync', [SupervisorPaymentController::class, 'sync'])->whereNumber('paymentId')->middleware('throttle:30,1')->name('payments.sync');
