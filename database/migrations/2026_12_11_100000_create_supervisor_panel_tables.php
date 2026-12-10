<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Supervisor panel, phases 2–4:
 *  - supervisor_notifications: in-app list + push record; UNIQUE(supervisor_id, dedup_key) is what stops the
 *    same issue from notifying twice.
 *  - technician_status_changes: every supervisor status change with its mandatory reason, and temporary
 *    suspensions (suspended_until / restored_at / cancelled_at).
 *  - supervisor_technician_notes: private notes (author + Support + super_admin).
 *  - support_tickets / support_ticket_messages: supervisor → Support tickets with response/resolution times.
 *  - settings rows for the configurable alert thresholds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supervisor_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supervisor_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 50);
            $table->string('dedup_key', 191);
            $table->string('title');
            $table->text('body');
            $table->json('data')->nullable();
            $table->timestamp('pushed_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->unique(['supervisor_id', 'dedup_key']);
            $table->index(['supervisor_id', 'read_at']);
        });

        Schema::create('technician_status_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('technician_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->string('reason', 500);
            $table->timestamp('suspended_until')->nullable();
            $table->timestamp('restored_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['technician_id', 'created_at']);
            $table->index(['suspended_until', 'restored_at', 'cancelled_at'], 'tsc_due_idx');
        });

        Schema::create('supervisor_technician_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('technician_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('author_id')->constrained('users')->cascadeOnDelete();
            $table->text('body');
            $table->timestamps();

            $table->index(['technician_id', 'author_id']);
        });

        Schema::create('support_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('technician_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('direct_appointment_id')->nullable()->constrained('direct_appointments')->nullOnDelete();
            $table->string('category', 50);
            $table->string('priority', 20)->default('normal');
            $table->string('subject');
            $table->text('description');
            $table->string('status', 20)->default('open');
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('assigned_at')->nullable();
            $table->timestamp('first_response_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'assigned_to']);
            $table->index(['created_by', 'status']);
        });

        Schema::create('support_ticket_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('support_ticket_id')->constrained('support_tickets')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('body');
            $table->timestamps();
        });

        $defaults = [
            'supervisor_alert_stuck_completion_minutes' => '15',
            'supervisor_alert_pending_payment_minutes'  => '30',
            'supervisor_alert_transfer_days'            => '3',
            'supervisor_alert_no_login_after_hour'      => '10',
            'supervisor_alert_lookback_days'            => '7',
        ];

        foreach ($defaults as $key => $value) {
            if (! DB::table('settings')->where('key', $key)->exists()) {
                DB::table('settings')->insert(['key' => $key, 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('support_ticket_messages');
        Schema::dropIfExists('support_tickets');
        Schema::dropIfExists('supervisor_technician_notes');
        Schema::dropIfExists('technician_status_changes');
        Schema::dropIfExists('supervisor_notifications');

        DB::table('settings')->where('key', 'like', 'supervisor_alert_%')->delete();
    }
};
