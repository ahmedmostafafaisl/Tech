<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Supervisors (routes/supervisor.php):
 *  - "supervisor" role (no extra permissions: the supervisor routes are gated by the role itself);
 *  - supervisor_technicians: each technician belongs to at most ONE supervisor (unique technician_id);
 *  - the supervisor default OTP settings — separate from the technicians' default OTP (otp_default_*), so
 *    turning one on never opens the other. Off by default. The keys start with otp_default_ on purpose:
 *    DefaultOtp::isProtectedKey() then hides them from the public /settings API (readable without login).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('supervisor_technicians')) {
            Schema::create('supervisor_technicians', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('supervisor_id')->index();   // users.id of the supervisor
                $table->unsignedBigInteger('technician_id')->unique();  // users.id of the technician (type tech)
                $table->unsignedBigInteger('assigned_by')->nullable();  // users.id of the Support user
                $table->timestamps();

                $table->foreign('supervisor_id')->references('id')->on('users')->cascadeOnDelete();
                $table->foreign('technician_id')->references('id')->on('users')->cascadeOnDelete();
            });
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $guard = Role::where('name', 'super_admin')->value('guard_name') ?? config('auth.defaults.guard', 'web');
        Role::firstOrCreate(['name' => 'supervisor', 'guard_name' => $guard]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'otp_default_supervisor_enabled' => 'false',
            'otp_default_supervisor_code' => '',
            'otp_default_supervisor_phones' => '',
        ] as $key => $value) {
            if (! DB::table('settings')->where('key', $key)->exists()) {
                DB::table('settings')->insert(['key' => $key, 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('supervisor_technicians');
        Role::where('name', 'supervisor')->delete();
        DB::table('settings')->whereIn('key', ['otp_default_supervisor_enabled', 'otp_default_supervisor_code', 'otp_default_supervisor_phones'])->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
