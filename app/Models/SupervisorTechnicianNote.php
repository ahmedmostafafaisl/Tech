<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupervisorTechnicianNote extends Model
{
    protected $fillable = ['technician_id', 'author_id', 'body'];

    public function author()
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
