<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Written by PaymentCompletionDispatcher::dispatch() (see PaidAmountApplication):
 *   applied_paid_amount: the part of DY365's PaidAmount actually needed for this appointment's required amount
 *     (after discount and local payments) — the PaidAmount sent to DY365 in the completion body.
 *   overpaid_amount: everything received beyond the required amount (e.g. paid for two items, kept one) —
 *     what may need to be refunded. 0 when nothing was overpaid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('direct_appointments', function (Blueprint $table) {
            if (! Schema::hasColumn('direct_appointments', 'applied_paid_amount')) {
                $table->decimal('applied_paid_amount', 10, 2)->nullable()->after('paid_amount');
            }

            if (! Schema::hasColumn('direct_appointments', 'overpaid_amount')) {
                $table->decimal('overpaid_amount', 10, 2)->nullable()->after('applied_paid_amount');
            }
        });
    }

    public function down(): void
    {
        Schema::table('direct_appointments', function (Blueprint $table) {
            $table->dropColumn(['applied_paid_amount', 'overpaid_amount']);
        });
    }
};
