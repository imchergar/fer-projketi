<?php

namespace Modules\Ticketing\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Ticketing\Database\Factories\EventFactory;

class Event extends Model
{
    use HasFactory;

    protected $table = 'ticketing_events';

    protected static function newFactory(): EventFactory
    {
        return EventFactory::new();
    }

    protected $fillable = [
        'name',
        'description',
        'starts_at',
        'price',
        'capacity',
        'tickets_sold',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'price' => 'decimal:2',
            'capacity' => 'integer',
            'tickets_sold' => 'integer',
        ];
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function availableTickets(): int
    {
        return max(0, $this->capacity - $this->tickets_sold);
    }
}
