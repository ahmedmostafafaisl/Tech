<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TechnicianStatusChange extends Model
{
    protected $fillable = [
        'technician_id', 'changed_by', 'from_status', 'to_status', 'reason',
        'suspended_until', 'restored_at', 'cancelled_at',
    ];

    protected $casts = ['suspended_until' => 'datetime', 'restored_at' => 'datetime', 'cancelled_at' => 'datetime'];

    public function changedBy()
    {
        return $this->belongsTo(User::class, 'changed_by');
    }

    /** A temporary suspension that has neither been restored nor cancelled. */
    public function scopeOpenSuspension($query)
    {
        return $query->whereNotNull('suspended_until')->whereNull('restored_at')->whereNull('cancelled_at');
    }
}
