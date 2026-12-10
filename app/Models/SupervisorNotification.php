<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupervisorNotification extends Model
{
    protected $fillable = ['supervisor_id', 'type', 'dedup_key', 'title', 'body', 'data', 'pushed_at', 'read_at'];

    protected $casts = ['data' => 'array', 'pushed_at' => 'datetime', 'read_at' => 'datetime'];
}
