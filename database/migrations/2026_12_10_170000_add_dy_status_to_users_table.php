<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * users.dy_status: the technician's status as DY365 reports it. The technician syncs write only this column;
 * users.status is the local, operational status (set by supervisors / admins) and is never overwritten by a
 * sync — except once, when a technician is first created from DY365. See TechnicianStatus.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'dy_status')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('dy_status', 50)->nullable()->after('status');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'dy_status')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('dy_status');
            });
        }
    }
};
