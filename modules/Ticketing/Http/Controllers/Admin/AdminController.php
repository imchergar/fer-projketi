<?php

namespace Modules\Ticketing\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ApiLogReader;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Ticketing\Enums\FiscalizationStatus;
use Modules\Ticketing\Enums\OrderStatus;
use Modules\Ticketing\Http\Requests\StoreEventRequest;
use Modules\Ticketing\Jobs\ReportOrderToFiscalizationJob;
use Modules\Ticketing\Models\Event;
use Modules\Ticketing\Models\Order;

/**
 * Operator-facing dashboard for the Ticketing module - metrics per event,
 * order management (storno), and manually re-triggering fiscalization.
 * Protected by HTTP Basic Auth (see EnsureBasicAdminAuth), not Sanctum: an
 * operator isn't a CRM customer. Lives entirely inside the module like
 * everything else here - the core has no idea this exists.
 */
class AdminController extends Controller
{
    public function dashboard()
    {
        // Eager-load each event's paid orders in one query instead of
        // querying per event inside the map() below (N+1) - this page is
        // read on every dashboard load, so it scales with event count
        // either way; eager loading just does it in 2 queries instead of
        // N+1.
        $events = Event::query()
            ->with(['orders' => fn ($q) => $q->where('status', OrderStatus::Paid)])
            ->get()
            ->map(function (Event $event) {
                $paidOrders = $event->orders;

                return (object) [
                    'event' => $event,
                    'orders_count' => $paidOrders->count(),
                    'revenue' => $paidOrders->sum('total_price'),
                    'fiscalization' => collect(FiscalizationStatus::cases())
                        ->mapWithKeys(fn ($status) => [
                            $status->value => $paidOrders->where('fiscalization_status', $status)->count(),
                        ]),
                ];
            });

        $allPaidOrders = Order::where('status', OrderStatus::Paid)->get();

        $overview = (object) [
            'events_count' => $events->count(),
            'orders_count' => $allPaidOrders->count(),
            'revenue' => $allPaidOrders->sum('total_price'),
            'tickets_sold' => $events->sum(fn ($row) => $row->event->tickets_sold),
            'fiscalization_failed' => $allPaidOrders->where('fiscalization_status', FiscalizationStatus::Failed)->count(),
            'fiscalization_success' => $allPaidOrders->where('fiscalization_status', FiscalizationStatus::Success)->count(),
            'fiscalization_pending' => $allPaidOrders->whereIn('fiscalization_status', [
                FiscalizationStatus::Pending, FiscalizationStatus::InProgress,
            ])->count(),
            'avg_fiscalization_attempts' => round($allPaidOrders->avg('fiscalization_attempts') ?? 0, 2),
        ];

        return view('ticketing::admin.dashboard', ['events' => $events, 'overview' => $overview]);
    }

    /**
     * The only way to create an event - Master-only (routes/admin.php),
     * there is no public API equivalent.
     */
    public function storeEvent(StoreEventRequest $request)
    {
        $event = Event::create($request->validated());

        return redirect()->route('ticketing.admin.dashboard')
            ->with('admin_status', "Događaj #{$event->id} \"{$event->name}\" je kreiran.");
    }

    public function orders(Request $request)
    {
        $orders = Order::query()
            ->with(['user', 'event', 'payment'])
            ->when($request->query('event_id'), fn ($q, $id) => $q->where('event_id', $id))
            ->when($request->query('fiscalization_status'), fn ($q, $status) => $q->where('fiscalization_status', $status))
            ->latest()
            ->paginate(25)
            ->withQueryString();

        return view('ticketing::admin.orders', [
            'orders' => $orders,
            'events' => Event::orderBy('name')->get(),
            'statuses' => FiscalizationStatus::cases(),
        ]);
    }

    /**
     * All API request/response traffic for one day, newest first - read
     * straight from the core's daily log files (App\Services\ApiLogReader,
     * written by App\Http\Middleware\LogApiRequests on every /api/* call,
     * not just Ticketing's), never a database table. A module reading a
     * core service is the normal direction (same as Order -> User); the
     * core still has no idea this admin view, or Ticketing itself, exists.
     *
     * `channel` picks which file: the general API log, or the separate
     * payments log (config/logging.php). `date` picks which day's file -
     * defaults to today. `q` searches across the request id, path, IP,
     * error message, and the raw request/response bodies all at once
     * (they're one JSON line) - whatever an operator remembers about a
     * call (an order id, an email, a code) is more likely to be in one of
     * those than in the path alone.
     */
    public function logs(Request $request, ApiLogReader $reader)
    {
        $channel = $request->query('channel') === 'payments' ? 'payments' : 'api_requests';
        $date = $request->query('date') ?: now()->format('Y-m-d');
        $search = trim((string) $request->query('q'));
        $page = max(1, (int) $request->query('page', 1));

        $result = $reader->read(
            channel: $channel,
            date: $date,
            search: $search !== '' ? $search : null,
            errorsOnly: $request->boolean('errors_only'),
            page: $page,
        );

        return view('ticketing::admin.logs', [
            'result' => $result,
            'channel' => $channel,
            'date' => $date,
            'search' => $search,
            'availableDates' => $reader->availableDates($channel),
        ]);
    }

    /**
     * Storno: releases the reserved tickets back to the event's pool and
     * marks the order cancelled. Does NOT retroactively alter a fiscal
     * record that already succeeded - see README "Design
     * decisions and trade-offs" for why that needs a separate storno
     * receipt instead, which this intentionally does not fabricate.
     */
    public function cancel(Order $order)
    {
        $cancelled = DB::transaction(function () use ($order) {
            // Conditional UPDATE, same idea as the purchase itself: of two
            // simultaneous clicks only one may return the tickets.
            $updated = Order::whereKey($order->id)
                ->where('status', '!=', OrderStatus::Cancelled)
                ->update(['status' => OrderStatus::Cancelled]);

            if ($updated === 0) {
                return false;
            }

            DB::table('ticketing_events')
                ->where('id', $order->event_id)
                ->decrement('tickets_sold', $order->quantity);

            return true;
        });

        if (! $cancelled) {
            return back()->with('admin_status', "Narudžba #{$order->id} je već stornirana.");
        }

        $order->refresh();
        $message = "Narudžba #{$order->id} stornirana, {$order->quantity} ulaznica vraćeno u ponudu.";

        if ($order->fiscalization_status === FiscalizationStatus::Success) {
            $message .= ' Upozorenje: narudžba je već bila fiskalizirana - ovo ne poništava fiskalni zapis, potreban je zaseban storno račun.';
        } elseif ($order->fiscalization_status === FiscalizationStatus::InProgress) {
            $message .= ' Upozorenje: prijava fiskalizaciji je upravo u tijeku - ako uspije, potreban je zaseban storno račun.';
        }

        return back()->with('admin_status', $message);
    }

    /**
     * Manually re-trigger fiscalization. Safe to click on any order,
     * including an already-successful one: the job's own idempotency guard
     * (ReportOrderToFiscalizationJob::handle()) makes that a no-op rather
     * than a duplicate fiscal report - the register (the mock gateway +
     * job) genuinely supports a safe resend, this isn't just a button that
     * happens not to break anything.
     */
    public function resendFiscalization(Order $order)
    {
        if ($order->status === OrderStatus::Cancelled) {
            return back()->with('admin_status', "Narudžba #{$order->id} je stornirana i ne prijavljuje se fiskalizaciji.");
        }

        ReportOrderToFiscalizationJob::dispatch($order->id);

        return back()->with('admin_status', "Fiskalizacija ponovno poslana u red za narudžbu #{$order->id}.");
    }
}
