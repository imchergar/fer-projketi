<?php

namespace Modules\Ticketing\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Modules\Ticketing\Models\Order;

/**
 * Sent after a successful purchase - queued so, same as fiscalization, the
 * customer's checkout request never waits on mail delivery. With
 * MAIL_MAILER=log (the default here, see .env.example) nothing actually
 * leaves the box: the full rendered email - tickets, barcodes and all -
 * lands in storage/logs/laravel.log, which is enough to see and verify the
 * whole flow locally without a real mail server.
 */
class TicketsPurchased extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Order $order,
    ) {}

    public function build(): self
    {
        return $this
            ->subject("Vaše ulaznice za {$this->order->event->name}")
            ->view('ticketing::mail.tickets-purchased', [
                'order' => $this->order,
                'event' => $this->order->event,
                'tickets' => $this->order->tickets,
            ]);
    }
}
