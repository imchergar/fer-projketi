<?php

namespace Modules\Ticketing\Enrichers;

use App\Models\User;
use App\Modules\Contracts\ProfileEnricher;

class TicketingProfileEnricher implements ProfileEnricher
{
    public function key(): string
    {
        return 'ticketing';
    }

    /**
     * @return array<string, mixed>
     */
    public function enrich(User $user): array
    {
        // "ticketingOrders" is attached to User from the outside, via
        // Model::resolveRelationUsing() in TicketingServiceProvider - the
        // core User class itself has no knowledge of this relation.
        $orders = $user->ticketingOrders()
            ->with('tickets', 'event')
            ->latest()
            ->get();

        return [
            'orders' => $orders->map(fn ($order) => [
                'id' => $order->id,
                'event' => $order->event->name,
                'quantity' => $order->quantity,
                'total_price' => (float) $order->total_price,
                'status' => $order->status->value,
                'fiscalization_status' => $order->fiscalization_status->value,
                'fiscalization_confirmation_number' => $order->fiscalization_confirmation_number,
            ])->all(),
            'tickets' => $orders->flatMap->tickets->map(fn ($ticket) => [
                'id' => $ticket->id,
                'code' => $ticket->code,
                'event' => $ticket->event->name,
            ])->all(),
        ];
    }
}
