<?php

namespace Modules\Ticketing\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Modules\Ticketing\Enums\FiscalizationStatus;
use Modules\Ticketing\Enums\OrderStatus;
use Modules\Ticketing\Exceptions\CardDeclinedException;
use Modules\Ticketing\Exceptions\PaymentVerificationException;
use Modules\Ticketing\Exceptions\SoldOutException;
use Modules\Ticketing\Jobs\ReportOrderToFiscalizationJob;
use Modules\Ticketing\Mail\TicketsPurchased;
use Modules\Ticketing\Models\Event;
use Modules\Ticketing\Models\Order;
use Modules\Ticketing\Models\Ticket;
use Modules\Ticketing\Services\Payment\Card;
use Modules\Ticketing\Services\Payment\PaymentGatewayInterface;
use Modules\Ticketing\Services\Payment\PaymentVerifier;

class TicketPurchaseService
{
    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly PaymentVerifier $verifier,
    ) {}

    /**
     * Buy $quantity tickets for $event on behalf of $user.
     *
     * Overselling is prevented by a single conditional UPDATE
     * ("decrement capacity WHERE enough capacity remains") rather than an
     * application-level lock. That single SQL statement is atomic in both
     * MySQL and PostgreSQL: when two requests race, the database itself
     * serialises the two UPDATEs, so only one of them can see the capacity
     * check pass. This avoids explicit row locks (and the deadlock/timeout
     * risk they bring under heavy contention) while still being 100%
     * correct for any number of concurrent buyers.
     *
     * $buyer, when given, records who actually placed a guest order (no
     * CRM login) - see Modules\Ticketing\Http\Controllers\GuestOrderController.
     * $user still always gets set (found-or-created by email) so every
     * order - guest or not - stays tied to a CRM user, same as the core
     * assignment's "korisnik uvijek ostaje isti" principle.
     *
     * $card drives the simulated gateway's outcome (see
     * SimulatedPaymentGateway::TEST_CARDS) - defaults to an always-approved
     * card for internal callers (tests, admin actions) that have no real
     * checkout form behind them.
     *
     * @param  array{buyer_type: string, first_name: string, last_name: string, email: string, phone: string, address: string, company_name?: string, oib?: string}|null  $buyer
     *
     * @throws SoldOutException when there aren't enough tickets left
     * @throws CardDeclinedException when the card is declined/expired/cancelled
     * @throws PaymentVerificationException if the gateway's signature doesn't check out
     */
    public function purchase(User $user, Event $event, int $quantity, ?array $buyer = null, ?Card $card = null): Order
    {
        $card ??= Card::fakeApproved();

        $order = DB::transaction(function () use ($user, $event, $quantity, $buyer, $card) {
            $updated = DB::table('ticketing_events')
                ->where('id', $event->id)
                ->whereRaw('tickets_sold + ? <= capacity', [$quantity])
                ->increment('tickets_sold', $quantity);

            if ($updated === 0) {
                throw new SoldOutException;
            }

            $event->refresh();

            /** @var Order $order */
            $order = Order::create([
                'user_id' => $user->id,
                'event_id' => $event->id,
                'quantity' => $quantity,
                'total_price' => $event->price * $quantity,
                'status' => OrderStatus::Paid,
                'fiscalization_status' => FiscalizationStatus::Pending,
                'fiscalization_attempts' => 0,
                ...($buyer ? [...$buyer, 'guest_token' => Str::random(40)] : []),
            ]);

            $this->chargeAndVerify($order, $card);

            // Created one at a time (not a bulk insert) because the ticket
            // number baked into the code - {event}-{year}-{ticket id} (see
            // TicketCodeGenerator) - needs the row's own id, which only
            // exists once it's actually been inserted. A placeholder UUID
            // avoids tripping the unique constraint in between the two
            // writes; the final code is guaranteed unique on its own since
            // it's derived from the primary key.
            for ($i = 0; $i < $quantity; $i++) {
                $ticket = Ticket::create([
                    'order_id' => $order->id,
                    'event_id' => $event->id,
                    'user_id' => $user->id,
                    'code' => (string) Str::uuid(),
                ]);
                $ticket->update(['code' => TicketCodeGenerator::generate($event, $ticket->id)]);
            }

            // Dispatched after the transaction commits: if we dispatched
            // immediately, a fast queue worker could pick the job up and
            // try to load an order that - from its point of view, on a
            // separate DB connection - doesn't exist yet.
            ReportOrderToFiscalizationJob::dispatch($order->id)->afterCommit();

            return $order->load(['tickets', 'payment', 'event']);
        });

        // Outside the transaction, so it only ever fires once the purchase
        // has actually committed - DB::transaction() only returns normally
        // on success, any exception above (sold out, declined card, etc.)
        // propagates to the caller instead of reaching this line.
        Mail::to($user->email)->queue(new TicketsPurchased($order));

        return $order;
    }

    /**
     * Charge the (simulated) gateway and independently re-verify its
     * signature before trusting the result - never just trust what a
     * payment processor claims. Every byte the gateway returned is stored
     * alongside the verification outcome, signature included, so the
     * record can be re-audited later without re-trusting anything.
     *
     * @throws CardDeclinedException
     * @throws PaymentVerificationException
     */
    private function chargeAndVerify(Order $order, Card $card): void
    {
        $charge = $this->gateway->charge($order, $card);
        $verified = $this->verifier->verify($charge->payload, $charge->signature);

        $order->payment()->create([
            'transaction_id' => $charge->payload['transaction_id'],
            'method' => $charge->payload['card_brand'],
            'card_last4' => $charge->payload['card_last4'],
            'amount' => $order->total_price,
            'currency' => $charge->payload['currency'],
            'payload' => $charge->payload,
            'signature' => $charge->signature,
            'verified' => $verified,
        ]);

        if (! $verified) {
            // Unreachable with the bundled simulated gateway (it signs with
            // the same secret the verifier checks against) - kept because
            // swapping in a real gateway must not silently skip this check.
            throw new PaymentVerificationException;
        }
    }
}
