<?php

namespace Modules\Ticketing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Ticketing\Rules\ValidCardNumber;
use Modules\Ticketing\Rules\ValidOib;

/**
 * Minimal checkout details for a buyer with no CRM account: always a
 * contact person (name, email, phone, address - needed to deliver the
 * e-ticket and for the fiscal receipt), plus company details when buying
 * as a business (OIB required for a valid Croatian B2B invoice).
 */
class GuestPurchaseTicketsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'quantity' => ['required', 'integer', 'min:1', 'max:20'],
            'buyer_type' => ['required', 'in:individual,business'],

            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['required', 'string', 'max:30'],
            'address' => ['required', 'string', 'max:255'],

            'company_name' => ['required_if:buyer_type,business', 'nullable', 'string', 'max:255'],
            'oib' => ['required_if:buyer_type,business', 'nullable', new ValidOib],

            'card_name' => ['required', 'string', 'max:255'],
            'card_number' => ['required', new ValidCardNumber],
            'card_expiry' => ['required', 'regex:/^\d{2}\/\d{2}$/'],
            'card_cvv' => ['required', 'digits_between:3,4'],
        ];
    }

    public function messages(): array
    {
        return [
            'company_name.required_if' => 'Naziv tvrtke je obavezan za poslovnu kupnju.',
            'oib.required_if' => 'OIB je obavezan za poslovnu kupnju.',
            'card_name.required' => 'Unesite ime i prezime s kartice.',
            'card_number.required' => 'Unesite broj kartice.',
            'card_expiry.required' => 'Unesite datum isteka kartice.',
            'card_expiry.regex' => 'Datum isteka mora biti u obliku MM/GG.',
            'card_cvv.required' => 'Unesite CVV/CVC broj.',
        ];
    }
}
