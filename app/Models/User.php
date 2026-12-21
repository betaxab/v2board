<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class User extends Model
{
    protected $table = 'v2_user';
    protected $dateFormat = 'U';
    protected $guarded = ['id', 'traffic_reset_seq'];
    protected $hidden = ['traffic_reset_seq'];
    protected $casts = [
        'traffic_reset_seq' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'last_login_at' => 'timestamp',
        'last_login_ip' => 'string'
    ];
}
