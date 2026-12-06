<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Holds direct_appointment_payments rows that were replaced by a new payment carrying the same
 * (book_id, payment_type, reference_id) — see DuplicatePaymentReference. The live table keeps its unique
 * index on that triple, so the earlier, still-unpaid row is moved here (not deleted) before the new one is
 * inserted: nothing is lost, and the live table never holds two rows for one reference.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('direct_appointment_payment_archives')) {
            return;
        }

        Schema::create('direct_appointment_payment_archives', function (Blueprint $table) {
            $table->id();
            // Copy of the original row, as it was when archived.
            $table->unsignedBigInteger('original_id')->index();
            $table->unsignedBigInteger('direct_appointment_id')->nullable()->index();
            $table->string('sales_order_id')->nullable();
            $table->string('book_id')->nullable();
            $table->decimal('price', 10, 2)->nullable();
            $table->string('status')->nullable();
            $table->text('verification_note')->nullable();
            $table->string('payment_type')->nullable();
            $table->string('phone')->nullable();
            $table->string('reference_id')->nullable();
            $table->string('gateway_order_id')->nullable();
            $table->string('payment_id')->nullable();
            $table->string('retrieval_reference_number')->nullable();
            $table->timestamp('original_created_at')->nullable();
            $table->timestamp('original_updated_at')->nullable();
            // Why and by whom it was archived.
            $table->string('archived_reason')->nullable();
            $table->string('archived_by_tech_id')->nullable();
            $table->unsignedBigInteger('archived_by_user_id')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->index(['book_id', 'payment_type', 'reference_id'], 'idx_dapa_book_type_ref');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('direct_appointment_payment_archives');
    }
};
