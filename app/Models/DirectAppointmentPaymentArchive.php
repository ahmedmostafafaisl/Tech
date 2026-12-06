<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Earlier unpaid payments replaced by a new payment with the same reference — see DuplicatePaymentReference. */
class DirectAppointmentPaymentArchive extends Model
{
    protected $table = 'direct_appointment_payment_archives';

    protected $guarded = ['id'];

    protected $casts = [
        'price' => 'decimal:2',
        'original_created_at' => 'datetime',
        'original_updated_at' => 'datetime',
        'archived_at' => 'datetime',
    ];
}
