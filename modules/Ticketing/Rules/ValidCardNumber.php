<?php

namespace Modules\Ticketing\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Standard Luhn checksum (ISO/IEC 7812) - the same format check every real
 * card form runs client-side before a number is even sent to a gateway.
 * Passing Luhn only proves the number is well-formed, not that a real card
 * exists behind it - see SimulatedPaymentGateway for the handful of test
 * numbers that drive the simulated outcome.
 */
class ValidCardNumber implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $digits = preg_replace('/\s+/', '', (string) $value);

        if (! preg_match('/^\d{13,19}$/', $digits)) {
            $fail('Broj kartice mora imati između 13 i 19 znamenki.');

            return;
        }

        $sum = 0;
        $alternate = false;

        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $digit = (int) $digits[$i];

            if ($alternate) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }

            $sum += $digit;
            $alternate = ! $alternate;
        }

        if ($sum % 10 !== 0) {
            $fail('Broj kartice nije ispravan.');
        }
    }
}
