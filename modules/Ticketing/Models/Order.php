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
        // Guest checkout only - null for orders placed by a logged-in user.
        'buyer_type',
        'first_name',
        'last_name',
        'email',
        'phone',
        'address',
        'company_name',
        'oib',
        'guest_token',
    ];

    public function isGuestOrder(): bool
    {
        return $this->guest_token !== null;
    }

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
        // A deleted user's orders are kept, and still name their buyer.
        return $this->belongsTo(User::class)->withTrashed();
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
