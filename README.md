# CRM + Ticketing

Laravel 12 / PHP 8.4 API: a CRM core (users) plus a **Ticketing** module
that can be enabled or disabled without touching the core at all. The
design centers on three things: a strict one-way dependency between the
core and its modules, correctness for concurrent purchases of the last
ticket, and a non-blocking integration with an external service that can
be slow or unreliable.

## Running it

```bash
cp .env.example .env     # .env is gitignored, so this is needed on a fresh clone
docker compose up -d --build
docker compose exec app php artisan db:seed
```

- **UI for manual testing**: `http://localhost:8000` - login, CRM (users,
  search, CRUD), events + buying tickets with payment (simulated) that
  live-tracks fiscalization status while it's processed in the background,
  a profile with orders/tickets. Vanilla HTML/CSS/JS, no build step
  (`public/assets`) - a plain client over `/api/*`, useful for exercising
  the API by hand rather than part of the service architecture itself.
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
- `docker compose up` brings up: `app` (generates `APP_KEY` if `.env`
  doesn't have one yet, migrates, then serves on :8000), `queue-worker`
  (processes fiscalization), `mysql`, `redis`. The
  host-facing MySQL/Redis ports are deliberately `3307`/`6380`
  (configurable via `FORWARD_DB_PORT` / `FORWARD_REDIS_PORT`) since
  `3306`/`6379` are often already taken locally.
  - `vendor/` is gitignored and not present on a fresh clone, so it has
    to come from inside the image (built by the Dockerfile's own
    `composer install`), not from the host - `docker-compose.yml` mounts
    it as its own named volume specifically so the top-level
    `.:/var/www/html` bind mount (needed so locally-edited PHP files take
    effect without rebuilding the image) doesn't shadow it.
  - `queue-worker` waits for `app` to report healthy before starting -
    both share the same bind-mounted `.env`, and `app` is the one that
    generates `APP_KEY` into it; without that ordering, both containers
    would race to generate it independently and corrupt the file.
  - On a completely fresh `mysql-data` volume, the official MySQL image's
    entrypoint briefly runs a disposable, socket-only "temporary server"
    (no TCP listener at all) to perform first-time initialization before
    starting the real one. The healthcheck pings `-h 127.0.0.1`, not
    `-h localhost` - the latter connects over the Unix socket for that
    literal hostname, which the temporary server still answers, so the
    container could be marked healthy a couple of seconds before anything
    is actually listening on port 3306. `app`'s `depends_on` would then
    proceed and its migration (which connects over TCP) would fail. Forcing
    TCP in the healthcheck means it can only ever succeed against the real
    server.
- Every service has `restart: unless-stopped`. This isn't cosmetic:
  Laravel deliberately **kills the entire `queue:work` process** when a
  job exceeds its `$timeout` (it can't safely interrupt and resume the
  same PHP execution mid-job) and expects an external supervisor to bring
  it back up
  ([laravel.com/docs/queues#timeouts](https://laravel.com/docs/queues)) -
  Docker's restart policy is that supervisor here. Without it, a single
  slow external-service response that trips the job timeout would kill
  the worker and leave every future order permanently unprocessed.

Quick trial run (swap in a seeded account's email/password - see `DatabaseSeeder`):

```bash
curl -s localhost:8000/api/events   # public, no token

TOKEN=$(curl -s -X POST localhost:8000/api/login -H 'Content-Type: application/json' \
  -d '{"email":"<seeded-email>","password":"<seeded-password>"}' | jq -r .data.token)

curl -s -X POST localhost:8000/api/events/2/purchase -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' -d '{"quantity":2,"card_name":"Test Buyer","card_number":"4242424242424242","card_expiry":"12/30","card_cvv":"123"}'
curl -s localhost:8000/api/orders/1 -H "Authorization: Bearer $TOKEN"   # fiscalization status + payment
curl -s localhost:8000/api/users/1 -H "Authorization: Bearer $TOKEN"   # profile + module data
```

### Tests

```bash
docker compose exec app php artisan test
# or locally, without Docker (uses SQLite in-memory, see phpunit.xml):
php artisan test
```

138 tests, covering: auth + registration, user CRUD/search, public event
browsing, **selling the last ticket under concurrency**, **fiscalization
is never sent twice** (including a regression test for the
`WithoutOverlapping` lock that never expired - see "Fiscalization"
below), retry/backoff, **payment - the signature is actually verified**
(a test that a tampered payload fails verification), **test cards**
(success/declined/expired/cancelled, Luhn validation, a declined card
leaves no trace), **checkout without an account** (guest, business
entity, OIB validation, order access via guest_token), **ticket
number/barcode/scan** (code format, the email with tickets is queued, a
ticket can be scanned exactly once - a second scan returns 409),
**request/response logs** (recorded, errors flagged, password/card
number never in plain text), **user deletion is blocked while a module
objects** (soft delete, see "Design decisions and trade-offs"), admin
panel and Swagger docs (Basic Auth), a profile that pulls data from
modules, and a smoke test that UI pages render.

The UI (`public/assets/app.js`) has no automated tests of its own beyond
that smoke test: it's a thin, stateless client over an already
extensively tested API - the logic worth testing (concurrency,
idempotency, retry) lives in the backend and is covered there. Testing
the interactivity itself (clicks, modals) would need a headless browser
(Dusk/Playwright), which is disproportionately heavy infrastructure for
what is, here, a manual test harness rather than a product surface.

## Architecture: core and module boundary

The dependency between the core and the Ticketing module runs in exactly
one direction: the module may depend on core entities and services, the
core never references the module. Concretely:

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
   `app/` or any shared config file. This is mechanically proven in
   `tests/Feature/ModuleDiscoveryTest.php` (fake modules are discovered
   from a temporary directory, enabled/disabled ones are separated out, a
   folder without `module.php` is silently ignored) - and can be checked
   by hand just as easily: drop a throwaway module folder with its own
   route into `modules/`, and it shows up in `route:list` immediately,
   with no change anywhere outside that folder.

   This replaces what would otherwise be a line in a shared
   `config/modules.php` that has to be added by hand for every module (a
   `use Modules\Ticketing\...` import in the core's config file) - that
   approach works for one module, but "however many modules" means
   touching a shared file every time a module is added. Discovery by
   convention removes that entirely.

   The module's own config lives with it too
   (`modules/Ticketing/config/ticketing.php`), as do its Swagger schemas
   (`modules/Ticketing/OpenApi/Schemas.php`).

   Enabling/disabling works through an env variable, with the decision
   living in the module's own `module.php`, not the core's config file:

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

4. **The `User -> Order` relation** isn't defined in
   `app/Models/User.php` (that would be a change to the core). Instead,
   the module attaches it from the outside in its own `boot()` via
   `User::resolveRelationUsing('ticketingOrders', ...)` - the standard
   Laravel technique for extending someone else's model without touching
   its file.

5. **The module's tables** are prefixed (`ticketing_events`,
   `ticketing_orders`, `ticketing_tickets`) and live in their own
   migrations under `modules/Ticketing/Database/Migrations`. The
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

   See "Design decisions and trade-offs" below for the reasoning (a
   cascade delete used to be able to take fiscal records down with it).

Adding the next module (e.g. Booking) means a new folder `modules/Booking`
with its own `ServiceProvider` and `module.php` - zero changes in `app/`,
and zero changes in any shared config file, since `ModuleManifest` finds
it on its own (see point 2 above).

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
approach: no risk of deadlock/timeout under heavy load, and the code is
shorter and easier to prove correct.

### Testing the concurrency guarantee

`tests/Feature/Ticketing/TicketPurchaseConcurrencyTest.php` tests this
logic **sequentially** (two calls one after another when 1 ticket is
left, then a check that `tickets_sold` is exactly 1, not 2). This is
deliberate: the PHPUnit process is single-threaded, and the SQLite
in-memory database (used by tests for speed and isolation from Docker)
doesn't support real parallel connections anyway. The sequential test
proves the **logic** is correct (check + decrement in a single query); a
third test in the same file directly proves the **atomicity** itself is
guaranteed by the database, by checking that the query returns 0 affected
rows when there isn't enough capacity.

For proof under real parallelism (real MySQL, real HTTP, real OS-level
concurrency), there's `scripts/concurrency-check.sh`:

```bash
docker compose up -d
./scripts/concurrency-check.sh http://localhost:8000 10
```

The script creates an event with capacity 1 (through the admin form, as the
seeded master - override with `ADMIN_AUTH=email:password`) and fires 10 real concurrent
HTTP requests (bash `&` + `wait`) at `POST /events/{id}/purchase`, then
checks that exactly 1 succeeded (201) and that `tickets_sold` never
exceeds capacity. Running it locally against this implementation yields:
**1 of 10 succeeds, 9 return 409, `tickets_sold=1`.**

## Public event browsing

`GET /api/events` and `GET /api/events/{id}` are public (no
`auth:sanctum`) - anyone can browse the catalog without an account, like
on any real ticketing site. This is a module-level decision
(`modules/Ticketing/routes/api.php`), not a change to the core's "API
requires login" rule - `routes/api.php` (core) stays untouched and every
core route still requires a token. Purchasing with an
account and the "my orders" list still require login
(`PublicEventsTest.php`). Creating an event isn't in the API at all - only
a `master` can do it, from the admin panel.

The UI reflects this: the "Events" tab is visible even without logging
in; clicking "Buy" without a token opens the login modal instead of
checkout.

## Payment: a signed and verified transaction record

Payment is simulated, but simulation here doesn't mean "set status=paid
and done" - `SimulatedPaymentGateway` returns the same shape of data a
real gateway/POS would: a `transaction_id`, a masked card, an amount, and
an **HMAC-SHA256 signature** over the whole payload. `PaymentVerifier`
then independently recomputes that signature and compares it
(`hash_equals`, timing-safe) before the order is trusted - the same
pattern used in reality to verify signed webhooks (Stripe, PayPal) or POS
receipts. Everything is stored in `ticketing_payments` (payload +
signature + verification result), not just the final outcome.

```php
// modules/Ticketing/Services/Payment/SimulatedPaymentGateway.php
$payload = ['transaction_id' => ..., 'amount' => ..., 'card_last4' => ..., ...];
$signature = hash_hmac('sha256', json_encode($payload), $secret);

// modules/Ticketing/Services/Payment/PaymentVerifier.php
hash_equals(hash_hmac('sha256', json_encode($payload), $secret), $signature);
```

The verification is tested against an actual failure, not just its
existence (`PaymentTest::test_a_tampered_payload_fails_signature_verification`)
- the amount is changed in the payload after signing, and the check must
fail.

Swapping in a real gateway doesn't require touching a binding -
`config('ticketing.payment.gateway')` (env `TICKETING_PAYMENT_GATEWAY`,
default `simulated`) goes through
`Modules\Ticketing\Services\Payment\PaymentGatewayFactory`, which either
recognizes a short name from its internal map (today just `simulated`),
or - if the value isn't a known name - treats it as a full class name
and resolves it through the container. Any class implementing
`PaymentGatewayInterface` can be selected this way just by changing the
env variable, without touching `PaymentGatewayFactory`,
`TicketingServiceProvider`, `TicketPurchaseService`, or anything else in
the module - all of it only depends on `PaymentGatewayInterface`, never
a concrete class. A new gateway's own credentials (API key, shop ID...)
get their own `ticketing.payment.*` config and their own contextual
binding in `TicketingServiceProvider::register()`, the same way
`SimulatedPaymentGateway` gets its `$secret` today - a class outside the
map, selected purely via `TICKETING_PAYMENT_GATEWAY=Full\Class\Name`,
processes a real purchase with no other change required. Mechanically
proven in `tests/Feature/Ticketing/PaymentGatewaySwitchTest.php`.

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
The principle that a given person always maps to the same CRM user holds
even for customers who never created an account - the same email on a
second guest purchase reuses the same user, it doesn't create a
duplicate.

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

Clicking "Cancel" on the 3D Secure screen (the customer backs out
mid-authorization, rather than using one of the predefined test-card
outcomes) leads to the same cancel page with the reason "The customer
closed the authorization window." - two things that both mean "the
customer backed out," one a UI action and the other a predefined card
outcome, both covered.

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
   also covers the case where the job is manually re-dispatched (e.g.
   from `artisan tinker`), where the first two layers don't help because
   it's no longer about concurrency but about a repeated call.
4. **The mock external service is itself idempotent** by `order_id`
   (`RandomFiscalizationClient` remembers the issued confirmation number
   in a cache) - even if everything above failed, the service would
   return the same confirmation number instead of a new one. This models
   how real fiscalization/payment services behave with an idempotency
   key the client sends.

Retry: `$tries` and `backoff()` are read from `modules/Ticketing/config/ticketing.php`
(default 5 attempts, backoff 5/15/30/60/120s). After the last failed
attempt, `failed()` marks the order as `fiscalization_status=failed` -
visible on `GET /api/orders/{id}` and on the user's profile.

The "slow response" case (`RandomFiscalizationClient` occasionally
`sleep(3..12)` seconds) is covered by the `$job->timeout` property (from
config, `request_timeout_seconds`) - if the call takes too long, the
queue worker kills the attempt and it's treated as a normal failure that
goes to retry. This is directly observable through
`docker compose logs queue-worker`: a typical sequence shows the first
attempt FAILED (error), the second taking 6s (slow response) then DONE
(success), with the order ending up at `fiscalization_status=success`,
`attempts=2`.

### Fiscalization 2.0 and what a production integration would need

`FiscalizationClientInterface` and `RandomFiscalizationClient` model the
*integration pattern* a real fiscalization client needs - async
dispatch, retry with backoff, per-order idempotency, a confirmation
number stored on the order - without implementing the actual Croatian
fiscal protocol. The mock's `confirmationNumber` is a stand-in for a real
**JIR**, generated locally rather than issued by the Tax Administration.

A production implementation behind the same interface would need to:

- Compute a **ZKI** (Zaštitni kod izdavatelja) client-side before every
  submission: OIB + timestamp + invoice number + business-space and
  device identifiers + total amount, signed with RSA-SHA1 using a
  FINA-issued certificate, then MD5-hashed and hex-encoded.
- Submit over signed SOAP/XML to the Tax Administration's Central
  Information System (CIS) and receive back a **JIR**
  (Jedinstveni identifikator računa), which - together with a QR code -
  must appear on the receipt.
- Respect a short response-time budget, with a defined offline fallback
  ("rezervni način rada") for when CIS is unreachable.
- Issue a **storno** as a new fiscal event with its own JIR/ZKI
  referencing the original receipt, never as a retroactive edit of the
  original - this is also why cancelling an already-fiscalized order
  here only raises a warning rather than reversing anything (see "Design
  decisions and trade-offs" below).
- Honour the statutory retention period: the taxpayer keeps records for
  6 years after the issuing year, and CIS itself retains submitted data
  for 11 years.

As of 1 January 2026 ("Fiskalizacija 2.0"), fiscalization of this kind is
required for B2C sales **regardless of payment method** - a card-paid,
non-cash sale (exactly this ticketing flow) is explicitly in scope, which
closes what used to be a narrower cash-register-only requirement.
Separately, B2B/B2G e-invoicing via *eRačun* became mandatory for VAT
payers on the same date (extending to all businesses from 1 January
2027) - that requirement governs invoices issued between businesses and
doesn't apply to this consumer-facing ticket-sales flow.

None of this changes the shape of the integration: a real client would
implement `FiscalizationClientInterface` against the CIS SOAP endpoint
with certificate-based signing, and the queued job, retry/backoff,
idempotency guards, and status tracking around it stay exactly as they
are.

## Load: 10,000 concurrent purchase attempts

```bash
docker compose up -d --scale queue-worker=6   # more processes for fiscalization
./scripts/load-test.sh http://localhost:8000 10000 150
```

No real load-testing tool (k6, Locust, ab, wrk) literally opens 10,000
connections at the same instant - they all cycle a fixed number of
"virtual users" through a large number of requests. The script does the
same: `xargs -P 150` keeps 150 curl processes in flight at once until all
10,000 requests against the same event (`Load Test Arena`, capacity
5000) are done - a realistic demonstration of a traffic spike at that
scale.

A typical run produces:

```
201 (bought):            5000
409 (sold out):          4974
dropped at TCP level:    26 (0% - dev-server capacity)
actual application errors: 0
tickets_sold now:        5000 / 5000
PASS: no overselling, no bad responses...
```

Two findings worth calling out:

1. **No one waits, nothing crashes, capacity is never exceeded.**
   `docker compose logs queue-worker` during the test shows multiple
   workers continuously processing fiscalization in the background,
   occasionally restarting themselves (expected - see the `$timeout`
   note above), with no effect on purchasing.

2. **~0.3% of requests are "dropped" at the TCP level** (`curl` exit
   28/56 - connection reset/timeout) before they even reach Laravel - a
   known limitation of `php artisan serve` (PHP's built-in dev server,
   not meant for production traffic) under extreme load, even with
   `PHP_CLI_SERVER_WORKERS=64`. A production deployment (php-fpm + nginx,
   or Octane) doesn't have this ceiling. Occasionally a request is
   **successfully processed** on the server (the ticket is reserved) but
   the response is lost before the client sees it - in one run,
   `tickets_sold` increased by 5000 while `curl` recorded only 4999
   successes. This isn't a bug in the purchase logic (the database is
   still correct, capacity is never exceeded), but a real,
   well-known distributed-systems problem: *a response can be lost even
   when the operation succeeded*. That's why production "buy/pay"
   endpoints require an **idempotency key** sent by the client - without
   one, a client that doesn't get a response and retries the same
   request buys *another* ticket instead of getting the first one
   confirmed. `POST /events/{id}/purchase` currently has no such
   mechanism - see "Possible next steps" below.

## Roles

Every CRM user (`users.role`, `App\Enums\UserRole`) has one of four
roles, ranked low-to-high - a higher role automatically gets everything a
lower one gets (`UserRole::atLeast()`, never compared with `===`
directly):

| Role | Can |
|---|---|
| `user` (default) | Nothing special - a plain CRM customer, only uses their own account via the API (can still view and edit their own profile via `/users/{their own id}`). |
| `support` | + Open the admin panel (Overview, Orders list, Logs) - view-only. Also the minimum to browse the full user list (`GET /users`) or view someone *else's* profile (`GET /users/{id}`) - the UI's "Users" tab stays hidden below this role, and doesn't even fetch the list. |
| `operator` | + Do something on the admin panel: storno an order, resend fiscalization, scan a ticket at the door. |
| `master` | + Create, edit and delete any user (`POST`/`PUT`/`DELETE /api/users`), change someone else's role, and create events in the admin panel. The last master can neither be deleted nor demoted - see "Design decisions and trade-offs". |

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
reference documentation (read-only), not an operator surface where an
action needs to be attributable to a specific person, so it stays one
shared HTTP Basic password (configurable via
`SWAGGER_BASIC_USER` / `SWAGGER_BASIC_PASSWORD`,
`App\Http\Middleware\EnsureSwaggerBasicAuth`), independent of CRM users
and their roles.

Public self-registration (`POST /api/register`) **never** reads `role`
from the request - the result is always a plain `user` role, regardless
of what's sent in the request body (tested:
`UserApiTest::test_self_registration_can_never_set_a_role`). The `role`
field is present and optional on `POST /api/users` and
`PUT /api/users/{user}` (only a master may handle it) - name/email/
password remain the only required fields; `role` just adds the ability
for a master to set it immediately, defaulting to `user` when omitted.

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
    total - "how much trouble there's been" in a single view. A `master`
    also gets the "Novi događaj" form here - the only way to create an
    event (`AdminController::storeEvent()`, 403 for any lower role).
  - **Orders** - every order (filterable by event/fiscalization status),
    with two actions. Both buttons require `operator` or above - `support`
    can see the list, but can't click (403):
    - **Storno** - returns the tickets to the pool
      (`AdminController::cancel()`); if the order was already
      successfully fiscalized, it shows a warning instead of pretending
      it reversed the fiscal record (see "Design decisions and
      trade-offs" below for how a real storno receipt would work - this
      doesn't implement that, it just doesn't hide the gap).
    - **Resend** - manually re-dispatches
      `ReportOrderToFiscalizationJob`. Safe to click on any order,
      including an already-successful one: the idempotency guard inside
      `handle()` (the same one that generally prevents double reporting)
      is what prevents duplicate fiscalization, not the admin controller
      - the mock gateway and job genuinely support a safe resend, this
      isn't a button that just happens not to break anything.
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
    **prepended**, not appended, to the `api` group. Appended, it would
    sit *inside* Laravel's own `SubstituteBindings` middleware - so a 404
    from a bad id in the route (route model binding finds no record,
    thrown before any controller even runs) or a 429 from throttling
    would pass through the pipeline without this middleware ever seeing
    them, so they'd never get logged. Prepended, `LogApiRequests` wraps
    the whole group and catches the exception via
    `try { $next($request) } catch`, renders it identically to how
    Laravel's default exception handler would (`report()` + `render()`
    via `Illuminate\Contracts\Debug\ExceptionHandler`), and only then
    logs the result - the client gets a byte-for-byte identical response
    as it would otherwise, except now *every* request leaves a trace.
    Regression test:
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
For a real SMTP relay (Mailtrap, Gmail, a self-hosted server) set
`MAIL_MAILER=smtp` + `MAIL_HOST`/`MAIL_PORT`/`MAIL_USERNAME`/
`MAIL_PASSWORD`; for AWS SES set `MAIL_MAILER=ses` +
`AWS_ACCESS_KEY_ID`/`AWS_SECRET_ACCESS_KEY`/`AWS_DEFAULT_REGION`
(`config/services.php` already has the `ses` block, and `aws/aws-sdk-php`
is a dependency specifically so the SES driver actually works, not just
exists in config) - no other file needs to change. With fake AWS keys
and `MAIL_MAILER=ses`/`smtp`, the mailer correctly resolves to
`Illuminate\Mail\Transport\SesTransport` /
`Symfony\...\EsmtpTransport` instead of the default `LogTransport`.

The ticket number (`Modules\Ticketing\Services\TicketCodeGenerator`) is
`{EVENT}-{YEAR}-{RANDOM CODE}`, e.g. `STANDUPC-2026-7K9XQPM2` - the event
name transliterated and shortened, the year from the event's date, and
the last part is 8 random characters (`random_int`, an alphabet without
visually similar characters 0/O, 1/I/L - easier to read off a printed
ticket). Deliberately not the ticket's row id or anything else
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

## Design decisions and trade-offs

**What happens to orders/tickets when the module is disabled?**
Disabling only removes *functionality* (routes, the profile enricher),
not *data*. Migrations aren't rolled back, tables and rows stay untouched
in the database - they're just no longer reachable through the API while
the module is disabled, and reappear as soon as the module is
re-enabled. This matches how feature flags usually behave in business
systems (hide, don't destroy), and matters for fiscal/accounting records
that shouldn't be deleted just because a feature is toggled off.

**Cancellation while a fiscalization report is in flight.**
An order can be cancelled from the admin panel ("Storno"). If its report is
still waiting in the queue or between retries, `handle()` sees the order is
cancelled and skips the call - there is no sale left to report. The
harder case, which is documented but not implemented, is when the external call is already in flight, or already
succeeded before the cancellation was recorded - at that point there's no
point pretending the report wasn't sent. Real fiscalization (Croatian
included, see "Fiscalization 2.0" above) handles this with a **storno
receipt** as a separate, subsequent fiscal event, never by deleting the
original record. The natural shape for this is an additional job
(`ReportStornoToFiscalizationJob`) dispatched when a cancellation happens
after `fiscalization_status=success` - which is exactly why the admin
"Storno" action today shows a warning instead of reversing anything (see
"Admin panel and API docs" above).

**User deletion and cross-module data.** The migrations for
`ticketing_orders` and `ticketing_tickets` originally had
`cascadeOnDelete()` on `user_id`. Deleting a user from the CRM
(`DELETE /api/users/{id}`) would silently delete their orders/tickets in
the module too - a problem given fiscal records carry a statutory
retention period (see "Fiscalization 2.0" above). This is addressed with:

- **`User` is soft-deleted** (`SoftDeletes`, a `deleted_at` column) - the
  row, and everything referencing it, stays in place; a deleted user just
  becomes unreachable (can't log in - excluded by Eloquent's default
  soft-delete scope - and no longer shows up in the user list).
- **`App\Modules\Contracts\UserDeletionGuard`** - the same SPI shape as
  `ProfileEnricher`, just "does anyone object?" instead of "does anyone
  have data to add?" - registered through a core
  `UserDeletionGuardRegistry` the same way `TicketingProfileEnricher`
  registers itself, so the core still has zero knowledge that Ticketing
  (or any guard) exists. `UserController::destroy()` asks the registry
  before deleting; the first module that objects wins, returned as a 409
  with its own message.
- **Ticketing implements it** (`TicketingUserDeletionGuard`): objects to
  deleting any user who has ever placed an order here, fiscalized or not
  - simpler and safer than trying to distinguish the two, and it only
  ever turns a delete into "kept, hidden" instead of "gone", since the
  user ends up soft-deleted either way once no module objects.
- **Defense in depth at the database level too:** both FKs changed from
  `cascadeOnDelete()` to `restrictOnDelete()`. Soft deletes mean the
  ON DELETE action should never fire in normal use, but a stray raw
  `DELETE`/`forceDelete()` now fails loudly at the database instead of
  quietly taking a fiscal record down with it.

  Tests: `UserApiTest::test_deleting_a_user_with_a_ticketing_order_is_blocked`,
  `test_deleting_a_user_without_any_ticketing_order_is_not_blocked_by_the_module`,
  `test_a_soft_deleted_user_can_no_longer_log_in`.

**The "last master" problem.** Introducing roles opens up a
chicken-and-egg/single-point-of-failure question: how does the very
first master even get created, given `POST /api/users` already requires
a master, and what happens if the last master gets deleted or demoted?
Two protections: `destroy()` and role changes are Master-only (the same
reasoning as creation - symmetric), and a check
(`UserController::isLastMaster()`) blocks deleting or demoting the last
remaining master - without it, the CRM could end up with no one able to
create or promote users, with no way back short of a direct database
edit. The first master still has to come from the seeder/migration -
there's deliberately no "become the first admin" self-service flow, since
that would be a privilege-escalation vector on an empty database.

## Security and reliability hardening

A few protections that aren't specific to any one feature above, each
verifiable with its own regression test:

1. **Login and registration are rate-limited.**
   `RateLimiter::for('login'/'register')` in `AppServiceProvider` allows
   5 attempts/minute, with `login` keyed by an email+IP pair - the same
   pattern Laravel Fortify uses, so rotating IPs doesn't bypass the limit
   on one account, and one bad actor on a shared IP doesn't block
   everyone else. Without this, a classic brute-force/credential-stuffing
   attempt against a publicly reachable login endpoint goes entirely
   unthrottled. Tests: `AuthTest::test_login_is_rate_limited_after_repeated_failures`
   and the equivalent for registration - the 6th attempt returns `429`.
2. **`AdminController::dashboard()` doesn't run a query per event.**
   Paid orders are eager-loaded once (`Event::query()->with(['orders' => ...])`)
   instead of being fetched separately inside a loop over events - an N+1
   pattern that would make the page get slower as the database grows. A
   regression test (`AdminTest::test_the_dashboard_does_not_run_a_query_per_event`)
   counts the actual SQL queries for 3 versus 15 events and asserts the
   count stays the same.
3. **`EnsureBasicAdminAuth` runs at constant time regardless of whether
   the email exists.** A lookup-then-check implementation (look up the
   user, only call `Hash::check()` if found) responds in a few
   milliseconds for an unknown email but always pays bcrypt's cost for a
   real one - measurable at roughly 10-140ms versus a consistent ~180ms,
   enough to enumerate which emails have CRM/admin accounts purely from
   response time, without ever guessing a password. `Hash::check()` now
   always runs - against a fixed dummy bcrypt hash when no user exists -
   so the cost, and the response time, is the same either way (both
   land around 0.18-0.23s). A timing assertion itself would be flaky in
   CI, so the regression test spies on the `Hash` facade instead, to
   assert the check actually runs for a nonexistent email.
4. **Browsing the user list and viewing someone else's profile require
   the `support` role**, not just being logged in. Enforced on both
   layers: `GET /users` requires role `support`+; `GET /users/{id}` lets
   anyone view their own profile (needed for "My profile") but requires
   `support`+ to view someone else's; the "Users" tab and its "+ New
   user" button are hidden client-side below the relevant role, and the
   app never fetches the user list for a plain customer in the first
   place. Editing someone else (`PUT /users/{id}`) is `master`-only: it can
   set a password, so anything looser would be an account takeover.
5. **Validation errors are in Croatian, matching the rest of the app.**
   `lang/hr/validation.php` (plus `auth.php`/`pagination.php` for
   completeness) covers every stock Laravel rule ("required", "email",
   "min", ...) - custom rules like the OIB/card-number checks already
   returned Croatian messages, but without this, anything using a stock
   rule silently fell back to English, exactly where a customer is most
   likely to read an error. `APP_LOCALE=hr` with `APP_FALLBACK_LOCALE=en`
   for anything not yet translated.
6. **A throttled request (`429`) returns a clean, Croatian message with
   no debug information** - not Laravel's default behavior under
   `APP_DEBUG=true` (the normal local setting), which includes a full PHP
   stack trace and server file paths in the JSON response, plus a
   hardcoded English "Too Many Attempts." A `429` is routine, expected
   behavior, not something to debug, so it's rendered the same way
   `AuthenticationException` already is (`bootstrap/app.php`).
7. **Every `/api/*` route returns JSON for 404/405, regardless of the
   `Accept` header.** Laravel decides whether a request "expects JSON"
   from the `Accept` header, not from which route matched - a client
   that sends a generic `Accept: */*` (a plain `curl` call, or Swagger
   UI's "Try it out" button) would otherwise get Laravel's full styled
   HTML error page back from a pure JSON API. `NotFoundHttpException` and
   `MethodNotAllowedHttpException` are rendered as clean JSON whenever
   `$request->is('api/*')`, regardless of `Accept` - everything else (the
   admin panel, Swagger's own HTML page) keeps the normal HTML behavior.
   `ApiErrorHandlingTest` covers both the fixed case and the
   deliberately-unchanged one (a non-`/api` 404 still renders HTML).
8. **A plain `abort()` on an API route no longer leaks a stack trace
   either.** `OrderController::show()`'s `abort_unless(..., 403, '...')`
   raises a generic `HttpException`, which - unlike the specific
   `AuthenticationException`/`ThrottleRequestsException`/
   `NotFoundHttpException`/`MethodNotAllowedHttpException` cases above -
   had no renderer of its own, so it fell through to Laravel's default
   handler and, with `APP_DEBUG=true`, put the full exception class,
   file, line, and stack trace into the JSON response. `bootstrap/app.php`
   now has a catch-all `HttpException` renderer, registered after the
   more specific 404/405 handlers so those still take priority, that
   returns a clean `{"message": ...}` for any other status code raised
   this way - a safety net for this call site and any future one.
   `ApiErrorHandlingTest::test_a_plain_abort_on_an_api_route_does_not_leak_a_stack_trace`.

## Possible next steps

- **An idempotency key on `POST /events/{id}/purchase`** - the load test
  above surfaces exactly why: the client would send an `Idempotency-Key`
  header, and the server would remember the result by that key (e.g. in
  Redis, with a short TTL) and, on a repeated request with the same key,
  return the identical response instead of buying a second ticket. This
  is the standard pattern for any "buy/pay" endpoint that needs to
  survive a lost response, not a niche edge case.
- **Finer-grained permissions within the core itself.** The role system
  (`user`/`support`/`operator`/`master`, ranked, no dependency on Spatie
  permissions - just one enum and two middlewares) covers the module
  boundary and the admin surfaces; a further step would be narrower
  scoping inside the core, e.g. distinguishing "edit your own profile"
  from "edit any user's name/email" more granularly than the current
  support/master split.
- **A storno/cancel flow for fiscalization**, as described in "Design
  decisions and trade-offs" above.
- **A real fiscalization client** implementing `FiscalizationClientInterface`
  against the Tax Administration's CIS endpoint with certificate-based
  ZKI signing (see "Fiscalization 2.0" above) in place of
  `RandomFiscalizationClient` - and, separately, a real payment gateway in
  place of `SimulatedPaymentGateway` (already a config/env change away,
  see `PaymentGatewayFactory` above). Neither change touches the rest of
  the system.
- **Laravel Horizon** instead of bare `queue:work` for queue
  monitoring/metrics in production, and **php-fpm + nginx** instead of
  `artisan serve` to remove the ~0.3% TCP-drop ceiling seen in the load
  test above.

## Technical notes

- PHP 8.4, Laravel 12, MySQL 8.4, Redis (queue + cache - needed for the
  atomic locks behind `ShouldBeUnique`/`WithoutOverlapping`, since the
  `database`/`file` cache driver doesn't support that reliably).
- `composer.lock` was resolved with PHP 8.4, so the `symfony/*` packages
  require `>=8.4.1` - that's why the Docker image uses
  `php:8.4-cli-alpine`, not 8.3.
- Tests (`phpunit.xml`) deliberately run on SQLite in-memory + sync
  queue, independent of Docker - they run fast and are isolated, while
  the Docker environment (MySQL + Redis) stays the source of truth for
  actual behavior under load (see `scripts/concurrency-check.sh`).
- `darkaonline/l5-swagger` was added purely for API docs (see "Admin
  panel and API docs") - a pure dev tool, it doesn't touch `/api/*`
  behavior.
- "Fer Projekti d.o.o." in the header/footer is a made-up name used
  purely for this project's visual identity (local, non-public) - no
  fake OIB/IBAN/company registration number was generated for it,
  since that would mean inventing official identifiers for a named
  entity.
