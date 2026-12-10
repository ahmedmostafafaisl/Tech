<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One technician in one supervisor's team (a technician belongs to at most one supervisor). */
class SupervisorTechnician extends Model
{
    protected $fillable = ['supervisor_id', 'technician_id', 'assigned_by'];

    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisor_id');
    }

    public function technician(): BelongsTo
    {
        return $this->belongsTo(User::class, 'technician_id');
    }
}
