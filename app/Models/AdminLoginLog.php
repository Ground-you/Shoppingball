<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdminLoginLog extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'success' => 'boolean',
            'revoked_at' => 'datetime',
            'logged_out_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
