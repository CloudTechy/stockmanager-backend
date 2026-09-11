<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class IdempotencyKey extends Model
{
    protected $fillable = [
        'key', 'user_id', 'endpoint', 'payload_hash', 'response_body', 'status'
    ];

    protected $casts = [
        'response_body' => 'array',
    ];
}
