<?php

namespace Modules\Ticketing\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Modules\Ticketing\Enums\FiscalizationStatus;
use Modules\Ticketing\Enums\OrderStatus;

class Order extends Model
{
    use HasFactory;

    protected $table = 'ticketing_orders';

    protected $fillable = [
        'user_id',
        'event_id',
        'quantity',
        'total_price',
        'status',
        'fiscalization_status',
        'fiscalization_attempts',
        'fiscalization_confirmation_number',
        'fiscalized_at',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'total_price' => 'decimal:2',
            'status' => OrderStatus::class,
            'fiscalization_status' => FiscalizationStatus::class,
            'fiscalization_attempts' => 'integer',
            'fiscalized_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class);
    }
}
