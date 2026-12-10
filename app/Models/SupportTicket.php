<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupportTicket extends Model
{
    public const STATUSES = ['open', 'assigned', 'in_progress', 'resolved', 'closed'];
    public const PRIORITIES = ['low', 'normal', 'high', 'urgent'];
    public const CATEGORIES = ['completion', 'payment', 'invoice', 'attachments', 'stock_transfer', 'technician_account', 'other'];

    protected $fillable = [
        'created_by', 'technician_id', 'direct_appointment_id', 'category', 'priority', 'subject', 'description',
        'status', 'assigned_to', 'assigned_at', 'first_response_at', 'resolved_at', 'closed_at',
    ];

    protected $casts = [
        'assigned_at' => 'datetime', 'first_response_at' => 'datetime',
        'resolved_at' => 'datetime', 'closed_at' => 'datetime',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function technician()
    {
        return $this->belongsTo(User::class, 'technician_id');
    }

    public function appointment()
    {
        return $this->belongsTo(DirectAppointment::class, 'direct_appointment_id');
    }

    public function messages()
    {
        return $this->hasMany(SupportTicketMessage::class)->orderBy('id');
    }

    /** Minutes from creation to the first Support reply; null until there is one. */
    public function firstResponseMinutes(): ?int
    {
        return $this->first_response_at ? (int) $this->created_at->diffInMinutes($this->first_response_at) : null;
    }

    /** Minutes from creation to resolution; null until resolved. */
    public function resolutionMinutes(): ?int
    {
        return $this->resolved_at ? (int) $this->created_at->diffInMinutes($this->resolved_at) : null;
    }
}
