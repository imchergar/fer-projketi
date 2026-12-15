<?php

namespace Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Modules\Ticketing\Exceptions\PaymentVerificationException;
use Modules\Ticketing\Exceptions\SoldOutException;
use Modules\Ticketing\Http\Requests\PurchaseTicketsRequest;
use Modules\Ticketing\Http\Resources\OrderResource;
use Modules\Ticketing\Models\Event;
use Modules\Ticketing\Models\Order;
use Modules\Ticketing\Services\TicketPurchaseService;

class OrderController extends Controller
{
    public function index(Request $request)
    {
        $orders = Order::query()
            ->where('user_id', $request->user()->id)
            ->with(['tickets', 'payment'])
            ->latest()
            ->paginate(15);

        return OrderResource::collection($orders);
    }

    public function show(Request $request, Order $order)
    {
        abort_unless($order->user_id === $request->user()->id, 403);

        return new OrderResource($order->load(['tickets', 'payment']));
    }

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
            );
        } catch (SoldOutException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (PaymentVerificationException $e) {
            return response()->json(['message' => $e->getMessage()], 402);
        }

        return (new OrderResource($order))->response()->setStatusCode(201);
    }
}
