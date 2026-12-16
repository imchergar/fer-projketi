<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One row per API request, written by App\Http\Middleware\LogApiRequests.
 * Core-owned (not Ticketing's) so it captures every module's API traffic,
 * not just one module's - a module admin panel (see Ticketing's "Logovi"
 * tab) is free to read it, same one-way dependency direction as any other
 * module depending on a core model.
 */
class RequestLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'request_id', 'method', 'path', 'status_code', 'duration_ms', 'ip_address',
        'user_id', 'request_body', 'response_body', 'error_message', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'request_body' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function isError(): bool
    {
        return $this->status_code >= 400;
    }
}
