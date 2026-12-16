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
        tags: ['Narudžbe'],
        security: [['sanctum' => []]],
        description: 'Narudžbe prijavljenog korisnika.',
        responses: [new OA\Response(response: 200, description: 'Stranicirana lista narudžbi (uključuje ulaznice i plaćanje)', content: new OA\JsonContent(properties: [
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
        tags: ['Narudžbe'],
        description: 'Vlasnik (prijavljen, Bearer token) ili gost koji u query stringu šalje svoj guest_token (vidi POST /events/{event}/purchase-guest).',
        parameters: [
            new OA\Parameter(name: 'order', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'guest_token', in: 'query', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Detalji narudžbe', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/Order')],
            )),
            new OA\Response(response: 403, description: 'Nije vlasnik i guest_token se ne poklapa', content: new OA\JsonContent(ref: '#/components/schemas/ErrorMessage')),
            new OA\Response(response: 404, description: 'Nepostojeća narudžba', content: new OA\JsonContent(ref: '#/components/schemas/ErrorMessage')),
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

        abort_unless($isOwner || $hasGuestToken, 403);

        return new OrderResource($order->load(['tickets', 'payment']));
    }

    #[OA\Post(
        path: '/events/{event}/purchase',
        tags: ['Narudžbe'],
        security: [['sanctum' => []]],
        description: 'Atomična kupnja - vidi TicketPurchaseService za garanciju protiv pretprodaje. Plaćanje je simulirano, ali potpisano i verificirano (HMAC-SHA256).',
        parameters: [new OA\Parameter(name: 'event', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['quantity', 'card_name', 'card_number', 'card_expiry', 'card_cvv'],
            properties: [
                new OA\Property(property: 'quantity', type: 'integer', minimum: 1, maximum: 20, example: 2),
                new OA\Property(property: 'card_name', type: 'string'),
                new OA\Property(property: 'card_number', type: 'string', description: 'Vidi SimulatedPaymentGateway::TEST_CARDS za testne brojeve i njihove ishode'),
                new OA\Property(property: 'card_expiry', type: 'string', example: '12/30'),
                new OA\Property(property: 'card_cvv', type: 'string', example: '123'),
            ],
        )),
        responses: [
            new OA\Response(response: 201, description: 'Narudžba uspješna - ulaznice su generirane, email i fiskalizacija su zakazani asinkrono', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/Order')],
            )),
            new OA\Response(response: 409, description: 'Nema dovoljno dostupnih ulaznica', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'message', type: 'string', example: 'Nažalost, nema dovoljno dostupnih ulaznica za ovaj događaj.')],
            )),
            new OA\Response(response: 402, description: 'Kartica odbijena/istekla/otkazana, ili potpis plaćanja nije uspio verifikaciju', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'message', type: 'string', example: 'Kartica je odbijena.')],
            )),
            new OA\Response(response: 422, description: 'Validacijska greška (npr. neispravan broj kartice)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')),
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
        tags: ['Narudžbe'],
        description: 'Kupnja bez prijave/računa. Interno se svejedno veže na CRM korisnika (find-or-create po emailu, bez lozinke) - jezgrin princip "korisnik uvijek ostaje isti" vrijedi i za goste.',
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
                new OA\Property(property: 'company_name', type: 'string', description: 'Obavezno za buyer_type=business'),
                new OA\Property(property: 'oib', type: 'string', description: 'Obavezno za buyer_type=business, 11 znamenki s valjanom kontrolnom znamenkom'),
                new OA\Property(property: 'card_name', type: 'string'),
                new OA\Property(property: 'card_number', type: 'string', description: 'Vidi SimulatedPaymentGateway::TEST_CARDS za testne brojeve i njihove ishode'),
                new OA\Property(property: 'card_expiry', type: 'string', example: '12/30'),
                new OA\Property(property: 'card_cvv', type: 'string', example: '123'),
            ],
        )),
        responses: [
            new OA\Response(response: 201, description: 'Narudžba uspješna - response uključuje guest_token za kasniji pristup narudžbi (GET /orders/{order}?guest_token=...)', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/Order')],
            )),
            new OA\Response(response: 409, description: 'Nema dovoljno dostupnih ulaznica', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'message', type: 'string', example: 'Nažalost, nema dovoljno dostupnih ulaznica za ovaj događaj.')],
            )),
            new OA\Response(response: 402, description: 'Kartica odbijena/istekla/otkazana', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'message', type: 'string', example: 'Kartica je odbijena.')],
            )),
            new OA\Response(response: 422, description: 'Validacijska greška (npr. neispravan OIB ili broj kartice)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')),
        ],
    )]
    public function purchaseAsGuest(
        GuestPurchaseTicketsRequest $request,
        Event $event,
        TicketPurchaseService $purchases,
    ) {
        $data = $request->validated();

        // Every order still belongs to a CRM User (the core's "the user
        // always stays the same" principle from the brief holds for
        // guests too) - found or created by email, with no usable
        // password: a guest never gets a login session.
        $user = User::firstOrCreate(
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
