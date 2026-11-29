<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two separate values, both describing used_balance at the moment PaymentCompletionDispatcher::dispatch()
 * actually ran (never written by preCheck(), which is read-only):
 *   total_used_balance: the full credit balance DY365 reported being available for this appointment.
 *   used_balance_applied: how much of it this appointment's own required_amount (after its discount, and
 *     after PaidAmount) actually needed/consumed — never the full total_used_balance unless the appointment
 *     genuinely needed that much. See RequiredAmountCalculator::calculateUsedBalanceApplied().
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('direct_appointments', function (Blueprint $table) {
            if (! Schema::hasColumn('direct_appointments', 'total_used_balance')) {
                $table->decimal('total_used_balance', 10, 2)->nullable()->after('used_balance');
                $table->decimal('used_balance_applied', 10, 2)->nullable()->after('total_used_balance');
            }
        });
    }

    public function down(): void
    {
        Schema::table('direct_appointments', function (Blueprint $table) {
            $table->dropColumn(['total_used_balance', 'used_balance_applied']);
        });
    }
};
