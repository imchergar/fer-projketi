<?php

namespace Modules\Ticketing\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Ticketing\Models\Order;

/**
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event_id' => $this->event_id,
            'quantity' => $this->quantity,
            'total_price' => (float) $this->total_price,
            'status' => $this->status->value,
            'fiscalization' => [
                'status' => $this->fiscalization_status->value,
                'attempts' => $this->fiscalization_attempts,
                'confirmation_number' => $this->fiscalization_confirmation_number,
                'fiscalized_at' => $this->fiscalized_at,
            ],
            'payment' => $this->whenLoaded('payment', fn () => $this->payment ? [
                'transaction_id' => $this->payment->transaction_id,
                'method' => $this->payment->method,
                'card_last4' => $this->payment->card_last4,
                'amount' => (float) $this->payment->amount,
                'currency' => $this->payment->currency,
                'signature' => $this->payment->signature,
                'verified' => $this->payment->verified,
            ] : null),
            'tickets' => TicketResource::collection($this->whenLoaded('tickets')),
            'created_at' => $this->created_at,
            // Only present on a guest order - this is the secret the guest
            // needs to come back to this page later (see the success-page
            // redirect in public/assets/app.js). Never set for an order
            // placed by a logged-in user.
            'guest_token' => $this->when($this->guest_token !== null, $this->guest_token),
            'buyer' => $this->when($this->buyer_type !== null, fn () => [
                'type' => $this->buyer_type,
                'first_name' => $this->first_name,
                'last_name' => $this->last_name,
                'email' => $this->email,
                'phone' => $this->phone,
                'address' => $this->address,
                'company_name' => $this->company_name,
                'oib' => $this->oib,
            ]),
        ];
    }
}
