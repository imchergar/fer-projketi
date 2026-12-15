<?php

namespace Modules\Ticketing\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Validates a Croatian OIB (tax identification number): 11 digits with an
 * ISO 7064 MOD 11-10 check digit. Published algorithm (used by Porezna
 * uprava / e-Građani and every Croatian invoicing system) - format-only,
 * this does not check the OIB is actually registered to a real taxpayer
 * (that would require calling the government's OIB validation web
 * service, out of scope for a simulated checkout).
 */
class ValidOib implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! preg_match('/^\d{11}$/', $value)) {
            $fail('OIB mora sadržavati točno 11 znamenki.');

            return;
        }

        $digits = array_map('intval', str_split($value));
        $a = 10;

        for ($i = 0; $i < 10; $i++) {
            $a = ($a + $digits[$i]) % 10;
            if ($a === 0) {
                $a = 10;
            }
            $a = ($a * 2) % 11;
        }

        $control = (11 - $a) % 10;

        if ($control !== $digits[10]) {
            $fail('OIB nije ispravan (kontrolna znamenka ne odgovara).');
        }
    }
}
