<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    use HasRoles, HasApiTokens, Notifiable;
    protected $guard_name = 'web';

    protected $fillable = [
        'tech_id',
        'username',
        'email',
        'phone',
        'pin_code',
        'otp',
        'password',
        'type',
        'image',
        'role',
        'status',
        'dy_status',
        'fcm_token',
        'warehouse_id',
        'personnel_number',
        'technician_rec_id',
        'account_number',
        'address',
        'main_warehouse_id',
        'department',
        'last_transfer_order_at',
    ];


    /**
     * Deactivating an account signs it out everywhere: whatever path sets status to inactive (admin panel,
     * Support, supervisor panel, a script), every Sanctum token of the account is deleted in the same save.
     * EnsureUserIsActive covers writes that bypass model events (query-builder updates).
     */
    protected static function booted(): void
    {
        static::saved(function (User $user) {
            if ($user->wasChanged('status') && $user->status === 'inactive') {
                $user->tokens()->delete();
            }

            // Any status change cancels a pending temporary-suspension restore ("restore only if untouched").
            // A restore marks its suspension restored before saving, so it is not cancelled by its own save.
            if ($user->wasChanged('status') && $user->type === 'tech') {
                \App\Services\Supervisor\TechnicianStatusService::cancelOpenSuspensions((int) $user->id);
            }
        });
    }

    protected $hidden = [
        'password',
        'remember_token',
        'pin_code',
        // The OTP and its bookkeeping must never be serialised: a raw User model
        // is returned by a few endpoints, and a readable OTP is a login credential.
        'otp',
        'otp_expires_at',
        'otp_verified_until',
    ];

    protected $casts = [
        'otp_expires_at'          => 'datetime',
        'otp_verified_until'      => 'datetime',
        'last_transfer_order_at'  => 'datetime',
    ];

    public function customerAppointments()
    {
        return $this->hasMany(Appointment::class, 'customer_id');
    }

    public function nearPayTerminal()
    {
        return $this->hasOne(NearPayTerminal::class, 'assigned_user_id');
    }


    public function technicianAppointments()
    {
        return $this->hasMany(Appointment::class, 'technician_id');
    }

    public function stock()
    {
        return $this->hasOne(UserStock::class);
    }

    public function tasks()
    {
        return $this->hasMany(Task::class, 'technician_id');
    }

    public function addresses()
    {
        return $this->hasMany(Address::class, 'user_id');
    }

    public function warehouseTransfers()
    {
        return $this->hasMany(WarehouseTransfer::class, 'tech_id');
    }

    // user logs

    public function logs()
    {
        return $this->hasMany(UserLog::class);
    }
    // user pin reset requests
    public function pinResetRequests()
    {
        return $this->hasMany(PinResetRequest::class);
    }

    // transfer orders
    public function transferOrders()
    {
        return $this->hasMany(TransferOrder::class, 'tech_id');
    }

    // appointment change status requests
    public function appointmentChangeStatusRequests()
    {
        return $this->hasMany(AppointmentChangeStatusRequest::class, 'technician_id');
    }

    // warehouses
    public function warehouses()
    {
        return $this->belongsToMany(Warehouse::class, 'user_warehouses', 'user_id', 'warehouse_id')
            ->withPivot('is_primary')
            ->withTimestamps();
    }
    protected function getUserWarehouses(User $user)
    {
        return $user->warehouses()->get();
    }

    // technician logs
    public function technicianLogs()
    {
        return $this->hasMany(TechnicianLog::class, 'tech_id', 'tech_id');
    }

    // direct appointments as technician
    public function directAppointments()
    {
        return $this->hasMany(DirectAppointment::class, 'tech_id', 'tech_id');
    }

    // favorite appointments
    public function favoriteAppointments()
    {
        return $this->hasMany(FavoriteAppointment::class);
    }

    // tech notifications
    public function techNotifications()
    {
        return $this->hasMany(TechNotification::class);
    }
}
