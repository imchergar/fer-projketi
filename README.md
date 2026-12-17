# CRM + Ticketing (take-home assignment)

Laravel 12 / PHP 8.4 API: a CRM core (users) + a **Ticketing** module that
can be enabled/disabled without a single change to the core. The focus was
on the separation between core and module, correctness for concurrent
purchases of the last ticket, and a correct, non-blocking integration with
an unreliable external service.

## Running it

```bash
cp .env.example .env     # already done in the repo, but just in case
docker compose up -d --build
docker compose exec app php artisan db:seed
```

- **UI for manual testing**: `http://localhost:8000` - login, CRM (users,
  search, CRUD), events + "buying" tickets with payment (simulated) that
  live-tracks fiscalization status while it's processed in the background,
  a profile with orders/tickets. Vanilla HTML/CSS/JS, no build step
  (`public/assets`), a plain client over `/api/*` - not part of the
  graded architecture, just makes it easier to manually try out what the
  API does.
- API: `http://localhost:8000/api`
- API documentation (Swagger/OpenAPI): `http://localhost:8000/api/documentation`
  - Basic Auth: one shared password, configurable via
    `SWAGGER_BASIC_USER` / `SWAGGER_BASIC_PASSWORD` - see "Roles" and
    "Admin panel and API docs" below.
- Admin panel (Ticketing module): `http://localhost:8000/admin/ticketing` -
  Basic Auth against a **real CRM user** with role `support` or above
  (seeded by `DatabaseSeeder` - see that file for the account). Three
  tabs: Overview (metrics), Orders (storno/resend fiscalization), Logs
  (every API request/response, errors in red).
- A plain-role demo user (no admin access) is also seeded - see
  `DatabaseSeeder` for the account.
- `docker compose up` brings up: `app` (migrates then serves on :8000),
  `queue-worker` (processes fiscalization), `mysql`, `redis`. The
  host-facing MySQL/Redis ports are deliberately `3307`/`6380`
  (configurable via `FORWARD_DB_PORT` / `FORWARD_REDIS_PORT`) since
  `3306`/`6379` are often already taken locally.
- Every service has `restart: unless-stopped`. This isn't cosmetic:
  Laravel deliberately **kills the entire `queue:work` process** when a
  job exceeds its `$timeout` (it can't safely interrupt and resume the
  same PHP execution mid-job) and expects an external supervisor to bring
  it back up
  ([laravel.com/docs/queues#timeouts](https://laravel.com/docs/queues)) -
  Docker's restart policy is that supervisor here. Discovered live: the
  mock service once simulated a "too slow" response (>8s), the worker
  legitimately died, and without a restart policy it would have stayed
  dead forever and silently stopped processing all future orders - a
  classic "works on my machine until you hit that one edge case" bug.

Quick trial run (swap in a seeded account's email/password - see `DatabaseSeeder`):

```bash
curl -s localhost:8000/api/events   # public, no token

TOKEN=$(curl -s -X POST localhost:8000/api/login -H 'Content-Type: application/json' \
  -d '{"email":"<seeded-email>","password":"<seeded-password>"}' | jq -r .data.token)

curl -s -X POST localhost:8000/api/events/2/purchase -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' -d '{"quantity":2}'
curl -s localhost:8000/api/orders/1 -H "Authorization: Bearer $TOKEN"   # fiscalization status + payment
curl -s localhost:8000/api/users/1 -H "Authorization: Bearer $TOKEN"   # profile + module data
```

### Tests

```bash
docker compose exec app php artisan test
# or locally, without Docker (uses SQLite in-memory, see phpunit.xml):
php artisan test
```

127 tests, focused on: auth + registration, user CRUD/search, public
event browsing, **selling the last ticket under concurrency**,
**fiscalization is never sent twice** (including a regression test for
the WithoutOverlapping lock that never expired - see "Fiscalization"
below), retry/backoff, **payment - the signature is actually verified**
(a test that a tampered payload fails verification), **test cards**
(success/declined/expired/cancelled, Luhn validation, a declined card
leaves no trace), **checkout without an account** (guest, business
entity, OIB validation, order access via guest_token), **ticket
number/barcode/scan** (code format, the email with tickets is queued, a
ticket can be scanned exactly once - a second scan returns 409),
**request/response logs** (recorded, errors flagged, password/card
number never in plain text), admin panel and Swagger docs (Basic Auth),
a profile that pulls data from modules, and a smoke test that UI pages
render.

The UI (`public/assets/app.js`) deliberately has no automated tests of
its own beyond that smoke test: it's a thin, stateless client over an
already extensively tested API - the actual logic worth testing
(concurrency, idempotency, retry) lives in the backend and is covered
there. Testing the interactivity itself (clicks, modals) would need a
headless browser (Dusk/Playwright), which is disproportionately heavy
infrastructure for something that's just a manual test harness, not part
of the graded deliverable.

## Architecture: how the core doesn't know the module exists

This was the assignment's main requirement, so here's concretely where
that shows up in the code:

1. **`routes/api.php`** (core) contains only `/login`, `/logout`, `/me`,
   `/users`. "Ticketing" or "events" are never mentioned anywhere. The
   module's routes are registered by
   `modules/Ticketing/TicketingServiceProvider::boot()` itself
   (`Route::middleware('api')->prefix('api')->group(...)`).

2. **Module discovery is fully automatic, with zero lines to edit
   anywhere in the core.** Every module carries its own
   `modules/<Name>/module.php`, which states its name, its
   ServiceProvider, (optionally) its seeder, and whether it's enabled -
   e.g. `modules/Ticketing/module.php` has
   `'enabled' => env('TICKETING_MODULE_ENABLED', true)`.
   `App\Modules\ModuleManifest` (core) just scans the `modules/*`
   directory looking for that file - the string "Ticketing" never
   appears anywhere in `app/`, nor does `use Modules\Ticketing\...`.
   `App\Providers\ModuleServiceProvider` and
   `database/seeders/DatabaseSeeder` call `ModuleManifest::enabled()`
   and register/run whatever they find. Adding a second, third, Nth
   module (e.g. Booking) means: a new folder `modules/Booking` with its
   own `ServiceProvider` and `module.php` - done, with zero changes in
   `app/` or any shared config file. This is also mechanically proven in
   `tests/Feature/ModuleDiscoveryTest.php` (fake modules are discovered
   from a temporary directory, enabled/disabled ones are separated out, a
   folder without `module.php` is silently ignored). Also verified live
   during development: a throwaway `modules/DemoBooking` with its own
   route was dropped in, it immediately showed up in `route:list`, with
   zero changes outside that folder - deleted after the check.

   This used to be a single line in `config/modules.php` that had to be
   added by hand for every module (a `use Modules\Ticketing\...` import
   in the core's config file) - it worked for one module, but "however
   many modules you want" meant touching that shared file every single
   time. Discovery by convention removes that entirely.

   Enabling/disabling still works the same way through an env variable,
   just that the decision now lives in the module's own `module.php`,
   not the core's config file. Verified live:

   ```bash
   docker compose run --rm -e TICKETING_MODULE_ENABLED=false app \
     php artisan route:list --path=api
   # -> /api/events, /api/orders etc. simply disappear, /api/users stays
   ```

3. **A user's profile** (`GET /api/users/{id}`) returns the core's basic
   data plus everything the enabled modules add, via:
   - `App\Modules\Contracts\ProfileEnricher` - an interface the core
     defines (SPI), which the module implements (`TicketingProfileEnricher`).
   - `App\Modules\ProfileEnricherRegistry` - the core's singleton that
     enrichers register themselves into from
     `TicketingServiceProvider::boot()`.
   - `UserController::show()` only knows about the registry, never about
     `Modules\Ticketing\*` classes.

4. **The `User -> Order` relation** wasn't added to `app/Models/User.php`
   (that would be a change to the core). Instead, the module attaches it
   from the outside in its own `boot()` via
   `User::resolveRelationUsing('ticketingOrders', ...)` - the standard
   Laravel technique for extending someone else's model without touching
   its file.

5. **The module's tables** are prefixed (`ticketing_events`,
   `ticketing_orders`, `ticketing_tickets`) and live in their own
   migrations under `modules/Ticketing/Database/Migrations`. The only
   dependency runs one way: the module has an FK on `users` (core), the
   core has no idea `ticketing_*` tables exist.

6. **Deleting a user** (`DELETE /api/users/{id}`) goes through the same
   SPI shape as point 3, in the other direction - "does any module
   object?" instead of "does any module have data to add?":
   - `App\Modules\Contracts\UserDeletionGuard` - the interface the core
     defines, which the module implements (`TicketingUserDeletionGuard`).
   - `App\Modules\UserDeletionGuardRegistry` - the core's singleton
     guards register themselves into from `TicketingServiceProvider::boot()`,
     same as the enricher above.
   - `UserController::destroy()` only knows about the registry; a module
     that objects returns a reason, surfaced as a 409, without the core
     ever knowing which module (or why) in its own code.

   See "Assumptions and intentionally open questions" below for why this
   exists (a cascade delete used to silently take fiscal records with it).

Adding the next module (e.g. Booking) means: a new folder
`modules/Booking`, its own `ServiceProvider`, its own `module.php`. Zero
changes in `app/`, and zero changes in any shared config file -
`ModuleManifest` finds it on its own (see section 2 above).

## Ticket sales: why you can't oversell

`Modules\Ticketing\Services\TicketPurchaseService::purchase()` doesn't
use `SELECT ... FOR UPDATE` or an application-level lock. Instead,
capacity and the check are **a single atomic SQL statement**:

```php
DB::table('ticketing_events')
    ->where('id', $event->id)
    ->whereRaw('tickets_sold + ? <= capacity', [$quantity])
    ->increment('tickets_sold', $quantity);
```

This is a single `UPDATE ... WHERE ...` that the database (identically in
MySQL and PostgreSQL) executes atomically at the row level - two
simultaneous buyers are naturally serialized through the row-level
locking the database does internally for every UPDATE. When the second
buyer's turn comes, their `WHERE` no longer passes, so they get 0
affected rows and the transaction aborts with a `SoldOutException` (the
API returns 409). The advantage over an explicit `lockForUpdate()`
approach: no risk of deadlock/timeout under heavy load, the code is
shorter and easier to prove correct.

### Testing the concurrency guarantee

`tests/Feature/Ticketing/TicketPurchaseConcurrencyTest.php` tests this
logic **sequentially** (two calls one after another when 1 ticket is
left, then a check that `tickets_sold` is exactly 1, not 2). This is
deliberate, not a way of dodging the problem: the PHPUnit process is
single-threaded, and the SQLite in-memory database (which tests use for
speed and isolation from Docker) doesn't support real parallel
connections anyway. The sequential test correctly proves the **logic** is
correct (check + decrement in a single query); a third test in the same
file directly proves the **atomicity** itself is guaranteed by the
database, by checking that the query returns 0 affected rows when there
isn't enough capacity.

For actual proof under real parallelism (real MySQL, real HTTP, real
OS-level concurrency), there's `scripts/concurrency-check.sh`:

```bash
docker compose up -d
./scripts/concurrency-check.sh http://localhost:8000 10
```

The script creates an event with capacity 1 and fires 10 real concurrent
HTTP requests (bash `&` + `wait`) at `POST /events/{id}/purchase`, then
checks that exactly 1 succeeded (201) and that `tickets_sold` never
exceeds capacity. Tested locally: **1 of 10 succeeds, 9 return 409,
`tickets_sold=1`.**

## Public event browsing

`GET /api/events` and `GET /api/events/{id}` are public (no
`auth:sanctum`) - anyone can browse the catalog without an account, like
on any real ticketing site. This is a module-level decision
(`modules/Ticketing/routes/api.php`), not a change to the core's "API
requires login" rule - `routes/api.php` (core) stays untouched and every
core route still requires a token. Purchasing, creating an event, and
everything around orders still requires login (`PublicEventsTest.php`).

The UI reflects this: the "Events" tab is visible even without logging
in; clicking "Buy" without a token opens the login modal instead of
checkout.

## Payment: a signed and verified transaction record

The assignment only asks for payment to be simulated, but simulation
here doesn't mean "set status=paid and done" - `SimulatedPaymentGateway`
returns the same shape of data a real gateway/POS would: a
`transaction_id`, a masked card, an amount, and an **HMAC-SHA256
signature** over the whole payload. `PaymentVerifier` then independently
recomputes that signature and compares it (`hash_equals`, timing-safe)
before the order is trusted - the same pattern used in reality to verify
signed webhooks (Stripe, PayPal) or POS receipts. Everything is stored in
`ticketing_payments` (payload + signature + verification result), not
just the final outcome.

```php
// modules/Ticketing/Services/Payment/SimulatedPaymentGateway.php
$payload = ['transaction_id' => ..., 'amount' => ..., 'card_last4' => ..., ...];
$signature = hash_hmac('sha256', json_encode($payload), $secret);

// modules/Ticketing/Services/Payment/PaymentVerifier.php
hash_equals(hash_hmac('sha256', json_encode($payload), $secret), $signature);
```

Also tested that the verification actually catches something, not just
that it exists
(`PaymentTest::test_a_tampered_payload_fails_signature_verification`) -
change the amount in the payload after signing and the check must fail.

Swapping in a real gateway isn't even a binding that needs touching -
`config('ticketing.payment.gateway')` (env `TICKETING_PAYMENT_GATEWAY`,
default `simulated`) goes through
`Modules\Ticketing\Services\Payment\PaymentGatewayFactory`, which either
recognizes a short name from its internal map (today just `simulated`),
or - if the value isn't a known name - treats it as a full class name
and resolves it through the container. Any class implementing
`PaymentGatewayInterface` can be selected this way just by changing the
env variable, without touching `PaymentGatewayFactory`,
`TicketingServiceProvider`, `TicketPurchaseService`, or anything else in
the module - all of it only knows about `PaymentGatewayInterface`, never
a concrete class. A new gateway's own credentials (API key, shop ID...)
get their own `ticketing.payment.*` config and their own contextual
binding in `TicketingServiceProvider::register()`, the same way
`SimulatedPaymentGateway` gets its `$secret` today. Verified live during
development: a throwaway class outside the map, selected purely via
`TICKETING_PAYMENT_GATEWAY=Full\Class\Name`, immediately processed a
real purchase - deleted after the check. Also mechanically proven in
`tests/Feature/Ticketing/PaymentGatewaySwitchTest.php`.

## Payment as real pages (redirect flow) + checkout without an account

Clicking "Buy" doesn't open a modal - the browser actually navigates to
`/placanje` (see `routes/web.php` + `router()` in
`public/assets/app.js`), the same as with real redirect-based gateways
(Stripe Checkout, WSPay, CorvusPay). After payment, the browser is sent
to `/placanje/uspjeh?order=ID` or `/placanje/otkazano?reason=...` -
cancelling before payment, sold out, failed signature verification, and
an expired session all lead to the same cancel page, each with its own
reason.

On `/placanje`, if the visitor isn't logged in, they're offered a choice:

- **Login** - an existing account.
- **Register** - `POST /api/register` (core, public) - deliberately
  separate from `POST /api/users`, which stays a CRM-operator action
  protected by login for manually adding users. After registering, the
  customer is immediately logged in (token) and continues as an
  authenticated buyer.
- **Continue as guest** - no password, no session. Asks for minimal
  details: first name, last name, email, mobile number, home address -
  plus, for a business entity, company name and OIB (with a real MOD
  11-10 check digit - `Modules\Ticketing\Rules\ValidOib`, the same
  algorithm as the Croatian Tax Administration; it only checks the
  format, not whether the OIB actually exists in the Tax Administration's
  system - that would require a call to an external government service).

A guest still gets a CRM user behind the scenes
(`User::firstOrCreate(['email' => ...], [..., 'password' => Hash::make(Str::random(40))])`
in `OrderController::purchaseAsGuest()`) - the password is random and
never revealed, so the guest can't log in with it
(`GuestCheckoutTest::test_the_guest_purchase_creates_no_password...`).
The core's "the user always stays the same" principle (from the original
assignment) thus holds even for customers who never created an account -
the same email on a second guest purchase reuses the same user, it
doesn't create a duplicate.

A guest has no session to prove their order is theirs, so
`POST /events/{id}/purchase-guest` also returns a `guest_token` (random,
40 characters) in the response - embedded in the redirect URL
(`/placanje/uspjeh?order=X&guest_token=Y`). `GET /orders/{id}` accepts
**either** the logged-in owner **or** a correct `guest_token` in the
query string (`hash_equals`, see `OrderController::show()`) - that route
is therefore deliberately not under the `auth:sanctum` middleware,
ownership is checked manually inside because there are two different
valid ways to prove it.

### Card + 3D Secure + test cards

After entering the order (logged in or guest), both paths lead to the
same step: entering the card, then a simulated 3D Secure confirmation,
then "processing" - visually the same steps as the WSPay/CorvusPay/Stripe
Checkout diagram (the bank asks for confirmation, then processing, then
return to the webshop with an outcome). The card number is checked with a
Luhn checksum (`Modules\Ticketing\Rules\ValidCardNumber`, the same
standard - ISO/IEC 7812 - every real checkout uses).

The outcome isn't random - it's driven by the card number, just like the
test mode of every real gateway (these specific numbers are Stripe's
publicly documented test numbers, reused here because they're already
Luhn-valid and many developers recognize them; see
`stripe.com/docs/testing`):

| Card number | Outcome |
|---|---|
| `4242 4242 4242 4242` | ✅ successful payment |
| `4000 0000 0000 0002` | ❌ declined card |
| `4000 0000 0000 0069` | 📅 expired card |
| `4000 0000 0000 9995` | 🚫 customer cancels authorization |

Every other Luhn-valid number passes, **except** if the entered expiry
date is actually in the past - `SimulatedPaymentGateway::evaluate()`
rejects those too, not just the named test card, because a real date
check must hold independently of the special test numbers. A
declined/expired/cancelled card leaves no trace: the whole
`DB::transaction()` in `TicketPurchaseService::purchase()` rolls back
(ticket, order, payment record - nothing is created), tested in
`TestCardTest::test_a_declined_card_reserves_no_ticket_and_creates_no_order`.

Clicking "Cancel" on the 3D Secure screen (the customer actually backs
out mid-authorization, not waiting on a test card) leads to the same
cancel page with the reason "The customer closed the authorization
window." - two things that both mean "the customer backed out," but one
is a UI action and the other a predefined card outcome, so both are
covered.

## Fiscalization: asynchronous, idempotent, with a bounded number of attempts

`Modules\Ticketing\Jobs\ReportOrderToFiscalizationJob` is dispatched
`->afterCommit()` immediately after an order succeeds - **the customer
never waits** on the external service because that call goes onto a
queue (Redis), processed by a separate `queue-worker` container.

"The same order is never reported twice" is covered at three independent
levels (each guards against a different failure scenario):

1. **`ShouldBeUnique`** - as long as a job for that order is already
   queued or running, a second dispatch for the same order is simply
   dropped.
2. **`WithoutOverlapping` middleware** - if two workers somehow still
   pick up the same order at the same time, only one actually executes
   `handle()`.
3. **A status check at the start of `handle()`** - the ultimate guard,
   independent of the queue: if the order is already `success`, we
   return immediately with no call to the external service at all. This
   also catches the case where someone manually re-dispatches the job
   (e.g. from `artisan tinker`), where the first two layers don't help
   because it's no longer about concurrency but about a repeated call.
4. **The mock external service is itself idempotent** by `order_id`
   (`RandomFiscalizationClient` remembers the issued confirmation number
   in a cache) - even if everything above failed, the service would
   return the same confirmation number instead of a new one. This models
   how real fiscalization/payment services behave with an idempotency
   key the client sends.

Retry: `$tries` and `backoff()` are read from `config/ticketing.php`
(default 5 attempts, backoff 5/15/30/60/120s). After the last failed
attempt, `failed()` marks the order as `fiscalization_status=failed` -
visible on `GET /api/orders/{id}` and on the user's profile.

The "slow response" case (`RandomFiscalizationClient` occasionally
`sleep(3..12)` seconds) is covered by the `$job->timeout` property (from
config, `request_timeout_seconds`) - if the call takes too long, the
queue worker kills the attempt and it's treated as a normal failure that
goes to retry. I saw this live through
`docker compose logs queue-worker`: the first attempt FAILED (error), the
second took 6s (slow response) then DONE (success), the order ended up
with `fiscalization_status=success`, `attempts=2`.

## Load: when 10,000 people want to buy a ticket at once

```bash
docker compose up -d --scale queue-worker=6   # more processes for fiscalization
./scripts/load-test.sh http://localhost:8000 10000 150
```

No real load-testing tool (k6, Locust, ab, wrk) literally opens 10,000
connections at the same instant - they all cycle a fixed number of
"virtual users" through a large number of requests. The script does the
same: `xargs -P 150` keeps 150 curl processes in flight at once until all
10,000 requests against the same event (`Load Test Arena`, capacity
5000) are done - that's a realistic and valid demonstration of "10,000
customers," just as much as a literal instant spike would be.

Actual result of one run:

```
201 (bought):            5000
409 (sold out):          4974
dropped at TCP level:    26 (0% - dev-server capacity)
actual application errors: 0
tickets_sold now:        5000 / 5000
PASS: no overselling, no bad responses...
```

Two findings worth mentioning:

1. **Nobody waited, nothing crashed the application, capacity was never
   exceeded** - exactly what the assignment asks for. `docker compose
   logs queue-worker` during the test shows 6 workers continuously
   processing fiscalization in the background, occasionally restarting
   themselves (expected - see the `$timeout` note below), with no effect
   on purchasing.

2. **~0.3% of requests were "dropped" at the TCP level** (`curl` exit
   28/56 - connection reset/timeout) before they even reached Laravel - a
   known limitation of `php artisan serve` (PHP's built-in dev server,
   explicitly not meant for production traffic) under extreme load, even
   with `PHP_CLI_SERVER_WORKERS=64`. A real deployment (php-fpm + nginx,
   or Octane) doesn't have this ceiling. On one occasion a request was
   **successfully processed** on the server (the ticket was reserved) but
   the response was lost before the customer found out -
   `tickets_sold` increased by 5000 while `curl` recorded only 4999
   successes out of 201. This isn't a bug in the purchase logic (the
   database is still correct, capacity was never exceeded), but a real,
   well-known distributed-systems problem: *a response can be lost even
   when the operation succeeded*. That's why real payments always require
   an **idempotency key** sent by the client - without it, a client that
   doesn't get a response and resends the same request buys *another*
   ticket instead of getting confirmation for the first one.
   `POST /events/{id}/purchase` currently has no such mechanism - see
   "What I'd do next."

## Roles

Every CRM user (`users.role`, `App\Enums\UserRole`) has one of four
roles, ranked low-to-high - a higher role automatically gets everything a
lower one gets (`UserRole::atLeast()`, never compared with `===`
directly):

| Role | Can |
|---|---|
| `user` (default) | Nothing special - a plain CRM customer, only uses their own account via the API (can still view their own profile via `GET /users/{their own id}`). |
| `support` | + Open the admin panel (Overview, Orders list, Logs) - view-only. Also the minimum to browse the full user list (`GET /users`) or view someone *else's* profile (`GET /users/{id}`) - the UI's "Users" tab stays hidden below this role, and doesn't even fetch the list. |
| `operator` | + Do something on the admin panel: storno an order, resend fiscalization, scan a ticket at the door. |
| `master` | + Create and delete users (`POST`/`DELETE /api/users`) and change someone else's role. The last master can neither be deleted nor demoted - see "Assumptions and intentionally open questions". |

The admin panel is protected by HTTP Basic Auth that is **not checked
against a shared password**, but against a real CRM user - email as the
username, a real password hash
(`App\Http\Middleware\EnsureBasicAdminAuth`), requiring `support` at
minimum. The resolved user is bound onto `$request`
(`setUserResolver()`), so the same generic
`App\Http\Middleware\EnsureMinimumRole` (`->middleware('role:operator')`)
works afterwards, also used on `auth:sanctum` routes like
`POST /api/users` - the middleware doesn't know or care how
`$request->user()` got populated, only whether that role reaches the
minimum.

Swagger/API docs are **deliberately not part of this role system** - it's
just reference documentation (read-only), not an operator surface where
an action should be attributable to a specific person, so it's still one
shared HTTP Basic password (configurable via
`SWAGGER_BASIC_USER` / `SWAGGER_BASIC_PASSWORD`,
`App\Http\Middleware\EnsureSwaggerBasicAuth`), independent of CRM users
and their roles.

Public self-registration (`POST /api/register`) **never** reads `role`
from the request - the result is always a plain `user` role, regardless
of what someone sends in the request body (tested:
`UserApiTest::test_self_registration_can_never_set_a_role`). The `role`
field is present and optional on `POST /api/users` and
`PUT /api/users/{user}` (only a master may handle it) - name/email/
password remain the only required fields, same as before; `role` just
adds the ability for a master to set it immediately, with a sensible
default (`user`) when omitted.

Seeded accounts for manual testing - see `DatabaseSeeder` for the actual
emails/passwords: one `master` role (opens everything) and one plain
`user` role (deliberately can't get through the admin Basic Auth, see
`AdminTest::test_admin_dashboard_rejects_a_plain_customer_even_with_the_right_password`).

## Admin panel and API docs

Two operator-facing surfaces, both behind HTTP Basic Auth, but
deliberately with **different verification models** (see "Roles" above
for why):

- **`/api/documentation`** - Swagger UI generated from `#[OA\...]`
  attributes on the controllers (`darkaonline/l5-swagger`). The raw spec
  (`/docs`) is equally protected - the API surface isn't publicly
  published. One shared password (configurable via
  `SWAGGER_BASIC_USER` / `SWAGGER_BASIC_PASSWORD`), not a CRM user - the
  documentation is a read-only reference, it doesn't need an action to be
  attributable to a specific person.
- **`/admin/ticketing`** - checks a real CRM account and their role
  (`App\Http\Middleware\EnsureBasicAdminAuth`), deliberately
  **independent of Sanctum**. Something is actually being done here
  (storno, resend, scan), so every action must be attributable to a
  specific user, not "whoever knew the shared password."
- **`/admin/ticketing`** - lives entirely inside the Ticketing module
  (`modules/Ticketing/Http/Controllers/Admin/AdminController.php`),
  registered from `TicketingServiceProvider::boot()` - the core still has
  no idea the module (or its admin panel) exists here either. Two pages:
  - **Overview** - revenue, tickets sold, and the breakdown of
    fiscalization status (successful/in progress/failed) per event and in
    total - "how much trouble there's been" in a single view.
  - **Orders** - every order (filterable by event/fiscalization status),
    with two actions. Both buttons require `operator` or above - `support`
    can see the list, but can't click (403):
    - **Storno** - returns the tickets to the pool
      (`AdminController::cancel()`); if the order was already
      successfully fiscalized, it shows a warning instead of pretending
      it reversed the fiscal record (see the open question about a
      storno receipt below - this doesn't solve it, it just doesn't hide
      it).
    - **Resend** - manually re-dispatches
      `ReportOrderToFiscalizationJob`. Safe to click on any order,
      including an already-successful one: the idempotency guard inside
      `handle()` (the same one that generally prevents double reporting)
      is what prevents duplicate fiscalization, not the admin controller
      - the register (the mock gateway + job) genuinely supports a safe
      resend, this isn't a button that just happens not to break
      anything.
  - **Logs** - every `/api/*` request/response, rows with an error
    (status ≥ 400) visually flagged red, an "errors only" filter, and a
    text search (`?q=...`) by request ID, path, IP, error message, or
    anything inside the request/response body content itself. Written by
    `App\Http\Middleware\LogApiRequests` - a **core** middleware (applied
    to the whole `api` group in `bootstrap/app.php`, not Ticketing
    specifically), so it captures any future module's traffic without
    that module having to do anything.

    **Not a database table.** A busy server logging every request as a DB
    row (full bodies included) turns that table into the single
    fastest-growing, most write-contended table in the database. Instead
    `LogApiRequests` writes one JSON object per line to a plain daily log
    file (`config/logging.php`'s `api_requests` channel, Monolog's
    `daily` driver + `JsonFormatter` - automatic date-based rotation,
    `storage/logs/api-requests-2026-12-17.log` and so on), which just
    grows on disk and ages itself out (`LOG_API_REQUESTS_DAYS`, default
    30) without the database ever noticing. Payment attempts
    (`purchase`/`purchase-guest`) are split into their own `payments`
    channel/file, so looking for "what happened with this charge" isn't a
    search through every `/api/events` call from the same day.

    The admin tab reads these files back through `App\Services\ApiLogReader`
    - a module depending on a core service, the same direction as `Order`
    → `User`; the core still has no idea Ticketing (or its admin panel)
    exists. The view lets an operator pick **which day** to look at (and
    which channel - general or payments), and the reader is built so a
    huge day's file can't take the server down reading it back: it streams
    the file one line at a time (`fopen`/`fgets`, never `file()` or
    `file_get_contents()`, which would load the whole file into memory at
    once), keeps only a bounded sliding window of the most recent matches
    in memory, and gives up after a fixed number of lines scanned
    (surfaced in the UI as "search results may be truncated, narrow your
    query") rather than scanning a multi-gigabyte file to the end. Same
    reasoning as not using the database for this in the first place -
    bound the worst case up front instead of hoping it never comes up.
    Passwords and card number/CVV are never stored in plain text
    (`LogApiRequests::redact()`) - tested in
    `RequestLoggingTest::test_password_and_card_fields_are_never_stored_in_plain_text`.

    Every request gets a **unique ID** (also returned as the
    `X-Request-Id` response header - useful for finding a specific call
    later, whether searching through the admin panel or outside it), the
    **duration in milliseconds** is measured, and request/response bodies
    are stored **in full**, not truncated. In the admin view, clicking
    "Show full request / response" opens both bodies through a simple
    JSON "beautifier" (plain JS in `logs.blade.php`): the body is
    pretty-printed again and color-separates keys/strings/numbers/
    booleans/null, and anything that isn't valid JSON (e.g. an SVG
    barcode) simply stays as plain text - no external library, just a
    regex over content that's already HTML-escaped.

    An important detail about middleware ordering: `LogApiRequests` is
    **prepended**, not appended, to the `api` group. Appended (as it
    originally was), it would sit *inside* Laravel's own
    `SubstituteBindings` middleware - so a 404 from a bad id in the route
    (route model binding finds no record, thrown before any controller
    even runs) or a 429 from throttling would pass through the pipeline
    without this middleware ever seeing them, so they'd never get
    logged. Prepended, `LogApiRequests` wraps the whole group and catches
    the exception via `try { $next($request) } catch`, renders it
    identically to how Laravel's default exception handler would
    (`report()` + `render()` via
    `Illuminate\Contracts\Debug\ExceptionHandler`), and only then logs the
    result - the client gets a byte-for-byte identical response as
    before, except now *every* request leaves a trace. Regression test:
    `RequestLoggingTest::test_a_404_from_a_failed_route_model_binding_is_still_logged`.

## Tickets: ticket number, barcode, door check-in

After a successful purchase: the confirmation page shows "📧 We've sent
the tickets to {email}" and actually sends an email
(`Modules\Ticketing\Mail\TicketsPurchased`, queued - the customer doesn't
wait for the mail to be sent, same as with fiscalization).
`MAIL_MAILER=log` by default - nothing actually leaves the machine, the
whole rendered email (subject, barcode, ticket code) ends up in
`storage/logs/laravel.log`, enough to see and verify the whole flow
locally without a real mail server.

**The mail provider is just as modular, without `TicketsPurchased` (or
anything else in the module) knowing which one is used.** Laravel itself
already does this through its mailer manager (`config/mail.php`) - the
`Mail::to(...)->queue(...)` call in
`TicketPurchaseService::purchase()` doesn't know or care whether
`MAIL_MAILER` is currently `log`, `smtp`, or `ses`; it's the same
principle as `PaymentGatewayFactory` above (one config/env value picks
the implementation, the calling code only depends on the abstraction).
So "no limitations": for a real SMTP relay (Mailtrap, Gmail, your own
server) set `MAIL_MAILER=smtp` + `MAIL_HOST`/`MAIL_PORT`/`MAIL_USERNAME`/
`MAIL_PASSWORD`; for AWS SES set `MAIL_MAILER=ses` +
`AWS_ACCESS_KEY_ID`/`AWS_SECRET_ACCESS_KEY`/`AWS_DEFAULT_REGION`
(`config/services.php` already has the `ses` block, `aws/aws-sdk-php` was
added as a dependency specifically so the SES driver actually works, not
just exists in config) - no other file is touched. Verified live: with
fake AWS keys and `MAIL_MAILER=ses`/`smtp` the mailer is correctly built
as `Illuminate\Mail\Transport\SesTransport` /
`Symfony\...\EsmtpTransport` instead of the default `LogTransport`.

The ticket number (`Modules\Ticketing\Services\TicketCodeGenerator`) is
`{EVENT}-{YEAR}-{RANDOM CODE}`, e.g. `STANDUPC-2026-7K9XQPM2` - the event
name transliterated and shortened, the year from the event's date, and
the last part is 8 random characters (`random_int`, an alphabet without
visually similar characters 0/O, 1/I/L - easier to read off a printed
ticket). Deliberately NOT the ticket's row id or anything else
sequential: a number that increases by one (`...-000042`, then
`...-000043`) reveals a pattern - anyone who sees one valid ticket can
guess the next one. A random code makes that impossible. Tickets are
therefore created with a bulk insert (the code doesn't depend on the row
id).

That number is also the barcode's content: `GET /api/tickets/{code}/barcode`
(public, `picqer/php-barcode-generator`, Code128 SVG) - the same
principle as a real printed barcode on a paper ticket, it doesn't reveal
anything that wouldn't otherwise be printed on it. Door check-in:

```
POST /api/tickets/{code}/scan   (admin.basic + role:operator - operator, not the customer)
```

The first scan returns `200 {"status":"scanned", ...}` and sets
`scanned_at`; every following scan of the same ticket returns
`409 {"status":"already_scanned", ...}` instead of silently "succeeding"
again - that's the only thing that actually makes a one-time ticket
one-time (test:
`TicketScanningTest::test_a_ticket_can_be_scanned_exactly_once`).

## Assumptions and intentionally open questions

**What happens to orders/tickets when the module is disabled?**
Assumption: disabling only removes *functionality* (routes, the profile
enricher), not *data*. Migrations aren't rolled back, tables and rows
stay untouched in the database - they're just no longer reachable
through the API while the module is disabled, and reappear as soon as
the module is re-enabled. This matches how feature flags usually behave
in business systems (hide, don't destroy), and matters for
fiscal/accounting records that you shouldn't just delete anyway.

**What if an order is cancelled while the report to the external service
is still in flight?**
Cancellation isn't implemented (it wasn't asked for), but here's how I'd
design it: `handle()` would, alongside the `fiscalization_status` check,
also check whether the order was cancelled in the meantime, and skip the
call if so. The harder case: if the external call is already in flight,
or already succeeded before the cancellation was recorded, there's no
point "pretending" the report wasn't sent - in real fiscalization
(Croatian included) this is handled with a **storno receipt** as a
separate, subsequent fiscal event, not by deleting the original record.
I'd implement this as an additional job (`ReportStornoToFiscalizationJob`)
dispatched when a cancellation happens after `fiscalization_status=success`.

**An additional question I noticed (and this one I fixed too):** the
migrations for `ticketing_orders` and `ticketing_tickets` had
`cascadeOnDelete()` on `user_id`. Deleting a user from the CRM
(`DELETE /api/users/{id}`) used to silently delete their orders/tickets in
the module too - questionable given fiscal records generally carry a
statutory retention period (see the fiscalization note below). Fixed with
exactly the design noted here originally:

- **`User` is soft-deleted** (`SoftDeletes`, a new `deleted_at` migration)
  - the row, and everything referencing it, stays in place; a deleted
  user just becomes unreachable (can't log in - excluded by Eloquent's
  default soft-delete scope - and no longer shows up in the user list).
- **`App\Modules\Contracts\UserDeletionGuard`** - the same SPI shape as
  `ProfileEnricher`, just "does anyone object?" instead of "does anyone
  have data to add?" - registered through a core
  `UserDeletionGuardRegistry` the exact same way `TicketingProfileEnricher`
  registers itself, so the core still has zero knowledge that Ticketing
  (or any guard) exists. `UserController::destroy()` asks the registry
  before deleting; the first module that objects wins, returned as a 409
  with its own message.
- **Ticketing implements it** (`TicketingUserDeletionGuard`): objects to
  deleting any user who has ever placed an order here, fiscalized or not
  - simpler and safer than trying to distinguish the two, and it can only
  ever turn a delete into "kept, hidden" instead of "gone", since the user
  ends up soft-deleted either way once no module objects.
- **Defense in depth at the database level too:** both FKs changed from
  `cascadeOnDelete()` to `restrictOnDelete()`. Soft deletes mean the
  ON DELETE action should never fire in normal use, but a stray raw
  `DELETE`/`forceDelete()` now fails loudly at the database instead of
  quietly taking a fiscal record down with it.

Tests: `UserApiTest::test_deleting_a_user_with_a_ticketing_order_is_blocked`,
`test_deleting_a_user_without_any_ticketing_order_is_not_blocked_by_the_module`,
`test_a_soft_deleted_user_can_no_longer_log_in`.

**A second additional question I noticed (and this one I fixed, not just
wrote down):** introducing roles opened up a "last master" problem - how
does the very first master even get created (chicken-and-egg, since
`POST /api/users` already requires a master), and what if the last
master gets deleted or demoted? Verified live during development: before
the fix, **any** logged-in user (including a plain customer) could
delete the master account via `DELETE /api/users/{id}` - that route had
no role check at all. Two fixes: `destroy()` is now Master-only (the
same reason as creation - symmetric), and a check was added that the
last master can neither be deleted nor demoted
(`UserController::isLastMaster()`) - without it, the CRM could end up
with no one allowed to create or promote users, with no way back short
of a direct database edit. The first master still has to come from the
seeder/migration (there's no "become the first admin" self-service flow
- that's a deliberate decision, not an oversight: that flow would be a
trivial privilege-escalation vector on an empty database).

## Follow-up best-practices review

A pass through the project looking for typical oversights, not something
the assignment itself asked for - two were found and fixed (not just
written down):

1. **There was no rate limiting on `POST /login` and `POST /register`.**
   Verified live before the fix: 10 wrong login attempts in a row, all
   10 went through with no restriction at all - a classic brute-force/
   credential-stuffing vector on a publicly reachable endpoint. Fixed
   with `RateLimiter::for('login'/'register')` in `AppServiceProvider`
   (5/min, `login` keyed by an email+IP pair - the same pattern Laravel
   Fortify uses, so rotating IPs doesn't bypass the limit on one
   account, and one bad actor on a shared IP doesn't block everyone
   else). Tested:
   `AuthTest::test_login_is_rate_limited_after_repeated_failures` and
   the equivalent for registration; confirmed live - the 6th attempt
   returns `429`.
2. **An N+1 query in `AdminController::dashboard()`.** The loop fetched
   paid orders separately for every event (`$event->orders()->get()`
   inside a `map()`) instead of eager-loading them in one query. Fixed
   with `Event::query()->with(['orders' => ...])`. A regression test
   (`AdminTest::test_the_dashboard_does_not_run_a_query_per_event`)
   counts the actual SQL queries for 3 versus 15 events and requires the
   count to stay the same - not just that the page works, but that it
   doesn't get slower as the database grows.
3. **A timing side-channel in `EnsureBasicAdminAuth`.** It looked up the
   user first and only called `Hash::check()` if one was found, so a
   request for a nonexistent email returned in a few milliseconds while a
   request for a real email always paid bcrypt's cost. Measured live:
   unknown email ~10-140ms, a real account ~180ms, every time - enough to
   reliably tell the two apart and enumerate which emails have CRM/admin
   accounts without ever guessing a password. Fixed by always running
   `Hash::check()` - against a fixed dummy bcrypt hash when no user
   exists - so the cost, and the response time, is the same either way.
   Verified live after the fix: both cases land at ~0.18-0.23s
   consistently. A timing assertion itself would be flaky in CI, so the
   regression test spies on the `Hash` facade instead, to assert the
   check actually runs for a nonexistent email.
4. **Any logged-in user - including a plain customer who'd just bought a
   ticket - could browse the full CRM user list and anyone else's
   profile**, both through the UI (the "Users" tab was only gated on
   being logged in, not on role) and directly through the API
   (`GET /users` and `GET /users/{id}` had no role check at all). Fixed
   on both layers: `GET /users` now requires role `support`+;
   `GET /users/{id}` lets anyone view their own profile (needed for "My
   profile") but requires `support`+ to view someone else's; the "Users"
   tab and its "+ New user" button are now hidden client-side for anyone
   below the relevant role, and the app no longer fetches the user list
   at all for a plain customer.
5. **Built-in validation errors were in English while the rest of the
   app is Croatian** (`APP_LOCALE` was `en` with no `lang/hr/` files) -
   custom rules like the OIB/card-number checks already returned Croatian
   messages, but anything using a stock Laravel rule ("required", "email",
   "min", ...) silently fell back to English, right where a customer is
   most likely to actually read an error. Added `lang/hr/validation.php`
   (plus `auth.php`/`pagination.php` for completeness) and switched
   `APP_LOCALE` to `hr` (fallback stays `en` for anything not translated).
6. **A throttled request (`429`) leaked a full PHP stack trace and server
   file paths into the JSON response**, plus the hardcoded English
   "Too Many Attempts." - Laravel's default behaviour for
   `ThrottleRequestsException` with `APP_DEBUG=true`, the normal local
   setting. A `429` is routine, expected behavior, not a bug to debug, so
   it's rendered the same way `AuthenticationException` already was
   (`bootstrap/app.php`): a plain, Croatian, trace-free message.
7. **A 404/405 on any `/api/*` route rendered as Laravel's full styled
   HTML error page instead of JSON** - reported live: a plain `curl`/
   Swagger UI "Try it out" request (both send `Accept: */*`, not
   `application/json`) for a ticket code that doesn't exist. Laravel
   decides whether a request "expects JSON" from the `Accept` header, not
   from which route matched, so a client that doesn't send that exact
   header got an HTML page back from a pure JSON API. Fixed the same way
   as the other two exception types above: `NotFoundHttpException` and
   `MethodNotAllowedHttpException` are rendered as clean JSON whenever
   `$request->is('api/*')`, regardless of `Accept` - everything else (the
   admin panel, Swagger's own HTML page) keeps Laravel's normal behavior.
   `ApiErrorHandlingTest` covers both the fixed and the explicitly-unfixed
   case (a non-`/api` 404 still renders HTML, on purpose).

## What I'd do next with more time

- **An idempotency key on `POST /events/{id}/purchase`** - discovered via
  load testing (see above): the client would send an `Idempotency-Key`
  header, and the server would remember the result by that key (e.g. in
  Redis, with a short TTL) and, on a repeated request with the same key,
  return the identical response instead of buying a second ticket. This
  is the standard pattern for any "buy/pay" endpoint that needs to
  survive lost responses, not just a niche edge case.
- ~~A role/permission layer~~ - added (see "Roles" above: `user`/`support`/
  `operator`/`master`, ranked, with no dependency on Spatie permissions
  at all - just one enum + two middlewares). What I'd add with more
  time: finer granulation within the core itself (currently any logged-in
  user may CRUD any other user except changing a role - e.g. "only your
  own profile" or "only a master may delete users" isn't implemented
  because it wasn't explicitly asked for).
- `UserDeletionGuard` as described above.
- A storno/cancel flow for fiscalization as described above.
- A real HTTP/payment client instead of `RandomFiscalizationClient`
  (fiscalization is still just one binding) / `SimulatedPaymentGateway`
  (payment is already a config/env change, see `PaymentGatewayFactory`
  above) - the rest of the system doesn't change for either one.
- Laravel Horizon instead of bare `queue:work` for queue
  monitoring/metrics in production, and php-fpm+nginx instead of
  `artisan serve` to also get rid of that ~0.3% TCP-drop ceiling from
  the load test.

## Technical notes

- PHP 8.4 (the assignment asks for 8.3+), Laravel 12, MySQL 8.4, Redis
  (queue + cache - needed for the atomic locks behind `ShouldBeUnique`/
  `WithoutOverlapping`, the `database`/`file` cache driver doesn't
  support that reliably).
- `composer.lock` was resolved with PHP 8.4, so the `symfony/*` packages
  require `>=8.4.1` - that's why the Docker image uses
  `php:8.4-cli-alpine`, not 8.3.
- Tests (`phpunit.xml`) deliberately run on SQLite in-memory + sync
  queue, independent of Docker - they run fast and are isolated, while
  the Docker environment (MySQL + Redis) stays the "source of truth" for
  actual behavior under load (see `scripts/concurrency-check.sh`).
- `darkaonline/l5-swagger` was added purely for API docs (see "Admin
  panel and API docs") - a pure dev tool, it doesn't touch `/api/*`
  behavior.
- "Fer Projekti d.o.o." in the header/footer is a made-up name used
  purely for this demo project's visual identity (local, non-public) -
  no fake OIB/IBAN/company registration number was generated for that
  company, because that would mean inventing official identifiers for a
  named entity, which I avoid regardless of context.
