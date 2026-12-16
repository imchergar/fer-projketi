<?php

namespace Modules\Ticketing\Services;

use Illuminate\Support\Str;
use Modules\Ticketing\Models\Event;

/**
 * Builds the human-readable ticket number printed on the ticket and
 * encoded in its barcode: {event}-{year of the event}-{unique ticket id}.
 * The ticket's own primary key is what makes the last segment unique and
 * sequential - no separate counter needed, and it's assigned only once the
 * row actually exists (see TicketPurchaseService), so two tickets can
 * never collide.
 */
class TicketCodeGenerator
{
    public static function generate(Event $event, int $ticketId): string
    {
        $slug = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', Str::ascii($event->name)));
        $slug = substr($slug, 0, 8) ?: 'EVT';

        return sprintf('%s-%s-%06d', $slug, $event->starts_at->format('Y'), $ticketId);
    }
}
