<?php

namespace Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\Ticketing\Exceptions\CardDeclinedException;
use Modules\Ticketing\Exceptions\PaymentVerificationException;
use Modules\Ticketing\Exceptions\SoldOutException;
use Modules\Ticketing\Http\Requests\GuestPurchaseTicketsRequest;
use Modules\Ticketing\Http\Requests\PurchaseTicketsRequest;
use Modules\Ticketing\Http\Resources\OrderResource;
use Modules\Ticketing\Models\Event;
use Modules\Ticketing\Models\Order;
use Modules\Ticketing\Services\Payment\Card;
use Modules\Ticketing\Services\TicketPurchaseService;
use OpenApi\Attributes as OA;

class OrderController extends Controller
{
    #[OA\Get(
        path: '/orders',
        tags: ['Orders'],
        security: [['sanctum' => []]],
        description: "The logged-in user's orders.",
        responses: [new OA\Response(response: 200, description: 'Paginated list of orders (includes tickets and payment)', content: new OA\JsonContent(properties: [
            new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/Order')),
            new OA\Property(property: 'links', ref: '#/components/schemas/PaginationLinks'),
            new OA\Property(property: 'meta', ref: '#/components/schemas/PaginationMeta'),
        ]))],
    )]
    public function index(Request $request)
    {
        $orders = Order::query()
            ->where('user_id', $request->user()->id)
            ->with(['tickets', 'payment'])
            ->latest()
            ->paginate(15);

        return OrderResource::collection($orders);
    }

    #[OA\Get(
        path: '/orders/{order}',
        tags: ['Orders'],
        description: 'The owner (logged in, Bearer token) or a guest sending their guest_token in the query string (see POST /events/{event}/purchase-guest).',
        parameters: [
            new OA\Parameter(name: 'order', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'guest_token', in: 'query', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Order details', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/Order')],
            )),
            new OA\Response(response: 403, description: "Not the owner, and guest_token doesn't match", content: new OA\JsonContent(ref: '#/components/schemas/ErrorMessage')),
            new OA\Response(response: 404, description: 'No such order', content: new OA\JsonContent(ref: '#/components/schemas/ErrorMessage')),
        ],
    )]
    public function show(Request $request, Order $order)
    {
        // Not behind auth:sanctum (see routes/api.php) because a guest has
        // no session at all - ownership is proven one of two ways: being
        // the logged-in owner, or holding the one-time guest_token link.
        $user = auth('sanctum')->user();
        $isOwner = $user && $order->user_id === $user->id;
        $hasGuestToken = $order->guest_token && hash_equals($order->guest_token, (string) $request->query('guest_token'));

        abort_unless($isOwner || $hasGuestToken, 403, 'Nemate pravo pregleda ove narudžbe.');

        return new OrderResource($order->load(['tickets', 'payment']));
    }

    #[OA\Post(
        path: '/events/{event}/purchase',
        tags: ['Orders'],
        security: [['sanctum' => []]],
        description: 'Atomic purchase - see TicketPurchaseService for the anti-overselling guarantee. Payment is simulated, but signed and verified (HMAC-SHA256).',
        parameters: [new OA\Parameter(name: 'event', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['quantity', 'card_name', 'card_number', 'card_expiry', 'card_cvv'],
            properties: [
                new OA\Property(property: 'quantity', type: 'integer', minimum: 1, maximum: 20, example: 2),
                new OA\Property(property: 'card_name', type: 'string'),
                new OA\Property(property: 'card_number', type: 'string', description: 'See SimulatedPaymentGateway::TEST_CARDS for test numbers and their outcomes'),
                new OA\Property(property: 'card_expiry', type: 'string', example: '12/30'),
                new OA\Property(property: 'card_cvv', type: 'string', example: '123'),
            ],
        )),
        responses: [
            new OA\Response(response: 201, description: 'Order successful - tickets generated, email and fiscalization scheduled asynchronously', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/Order')],
            )),
            new OA\Response(response: 409, description: 'Not enough tickets available', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'message', type: 'string', example: 'Nažalost, nema dovoljno dostupnih ulaznica za ovaj događaj.')],
            )),
            new OA\Response(response: 402, description: 'Card declined/expired/cancelled, or the payment signature failed verification', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'message', type: 'string', example: 'Kartica je odbijena.')],
            )),
            new OA\Response(response: 422, description: 'Validation error (e.g. an invalid card number)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')),
        ],
    )]
    public function purchase(
        PurchaseTicketsRequest $request,
        Event $event,
        TicketPurchaseService $purchases,
    ) {
        try {
            $order = $purchases->purchase(
                $request->user(),
                $event,
                $request->integer('quantity'),
                card: $this->cardFromRequest($request),
            );
        } catch (SoldOutException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (CardDeclinedException|PaymentVerificationException $e) {
            return response()->json(['message' => $e->getMessage()], 402);
        }

        return (new OrderResource($order))->response()->setStatusCode(201);
    }

    private function cardFromRequest(Request $request): Card
    {
        return new Card(
            $request->string('card_name')->toString(),
            $request->string('card_number')->toString(),
            $request->string('card_expiry')->toString(),
            $request->string('card_cvv')->toString(),
        );
    }

    #[OA\Post(
        path: '/events/{event}/purchase-guest',
        tags: ['Orders'],
        description: 'Purchase without logging in/an account. Internally still tied to a CRM user (find-or-create by email, no password) - the core\'s "the user always stays the same" principle holds for guests too.',
        parameters: [new OA\Parameter(name: 'event', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['quantity', 'buyer_type', 'first_name', 'last_name', 'email', 'phone', 'address'],
            properties: [
                new OA\Property(property: 'quantity', type: 'integer', minimum: 1, maximum: 20),
                new OA\Property(property: 'buyer_type', type: 'string', enum: ['individual', 'business']),
                new OA\Property(property: 'first_name', type: 'string'),
                new OA\Property(property: 'last_name', type: 'string'),
                new OA\Property(property: 'email', type: 'string', format: 'email'),
                new OA\Property(property: 'phone', type: 'string'),
                new OA\Property(property: 'address', type: 'string'),
                new OA\Property(property: 'company_name', type: 'string', description: 'Required for buyer_type=business'),
                new OA\Property(property: 'oib', type: 'string', description: 'Required for buyer_type=business, 11 digits with a valid check digit'),
                new OA\Property(property: 'card_name', type: 'string'),
                new OA\Property(property: 'card_number', type: 'string', description: 'See SimulatedPaymentGateway::TEST_CARDS for test numbers and their outcomes'),
                new OA\Property(property: 'card_expiry', type: 'string', example: '12/30'),
                new OA\Property(property: 'card_cvv', type: 'string', example: '123'),
            ],
        )),
        responses: [
            new OA\Response(response: 201, description: 'Order successful - the response includes a guest_token for later access to the order (GET /orders/{order}?guest_token=...)', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/Order')],
            )),
            new OA\Response(response: 409, description: 'Not enough tickets available', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'message', type: 'string', example: 'Nažalost, nema dovoljno dostupnih ulaznica za ovaj događaj.')],
            )),
            new OA\Response(response: 402, description: 'Card declined/expired/cancelled', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'message', type: 'string', example: 'Kartica je odbijena.')],
            )),
            new OA\Response(response: 422, description: 'Validation error (e.g. an invalid OIB or card number)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')),
        ],
    )]
    public function purchaseAsGuest(
        GuestPurchaseTicketsRequest $request,
        Event $event,
        TicketPurchaseService $purchases,
    ) {
        $data = $request->validated();

        // Every order still belongs to a CRM User (the core's "the user
        // always stays the same" principle holds for guests too) - found
        // or created by email, with no usable password: a guest never gets
        // a login session. withTrashed() because a soft-deleted user still
        // owns their (unique) email: the order is attached to that same
        // person, whose account stays deleted.
        $user = User::withTrashed()->firstOrCreate(
            ['email' => $data['email']],
            [
                'name' => $data['buyer_type'] === 'business'
                    ? $data['company_name']
                    : "{$data['first_name']} {$data['last_name']}",
                'password' => Hash::make(Str::random(40)),
            ],
        );

        try {
            $order = $purchases->purchase(
                $user,
                $event,
                (int) $data['quantity'],
                collect($data)->only([
                    'buyer_type', 'first_name', 'last_name', 'email',
                    'phone', 'address', 'company_name', 'oib',
                ])->all(),
                $this->cardFromRequest($request),
            );
        } catch (SoldOutException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (CardDeclinedException|PaymentVerificationException $e) {
            return response()->json(['message' => $e->getMessage()], 402);
        }

        return (new OrderResource($order))->response()->setStatusCode(201);
    }
}
