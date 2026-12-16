<?php

namespace Modules\Ticketing\Services;

use Illuminate\Support\Str;
use Modules\Ticketing\Models\Event;

/**
 * Builds the human-readable ticket number printed on the ticket and
 * encoded in its barcode: {event}-{year of the event}-{random code}.
 *
 * The last segment is NOT the ticket's row id or any other sequential
 * counter - a predictable, incrementing ticket number lets anyone who has
 * ever seen one valid code guess the next one (e.g. "...-000042" implies
 * "...-000043" probably exists too), which defeats the point of a barcode
 * being hard to forge. 8 random characters from a 32-symbol alphabet is
 * ~1*10^12 possibilities - no realistic volume of tickets for one event
 * makes guessing or enumerating codes practical.
 */
class TicketCodeGenerator
{
    // Excludes visually ambiguous characters (0/O, 1/I/L) so a code is
    // still easy to read back off a printed ticket or a phone screen.
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    private const SUFFIX_LENGTH = 8;

    public static function generate(Event $event): string
    {
        $slug = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', Str::ascii($event->name)));
        $slug = substr($slug, 0, 8) ?: 'EVT';

        return sprintf('%s-%s-%s', $slug, $event->starts_at->format('Y'), self::randomSuffix());
    }

    private static function randomSuffix(): string
    {
        $suffix = '';

        for ($i = 0; $i < self::SUFFIX_LENGTH; $i++) {
            $suffix .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $suffix;
    }
}
