# CRM + Ulaznice (probni zadatak)

Laravel 12 / PHP 8.4 API: jezgra CRM-a (korisnici) + modul **Ulaznice** koji se
može uključiti/isključiti bez ijedne izmjene u jezgri. Fokus je bio na
odvojenosti jezgre i modula, točnosti kod istovremene kupnje zadnje ulaznice,
i korektnoj, neblokirajućoj integraciji s nepouzdanim vanjskim servisom.

## Pokretanje

```bash
cp .env.example .env     # već odrađeno u repou, ali za svaki slučaj
docker compose up -d --build
docker compose exec app php artisan db:seed
```

- **UI za ručno testiranje**: `http://localhost:8000` - login, CRM (korisnici,
  pretraga, CRUD), događaji + "kupnja" ulaznica s plaćanjem (simulirano) koje
  uživo prati status fiskalizacije dok se obrađuje u pozadini, profil s
  narudžbama/ulaznicama. Vanilla HTML/CSS/JS, bez build koraka (`public/assets`),
  čisti klijent nad `/api/*` - nije dio ocjenjivane arhitekture, samo olakšava
  ručno isprobavanje onoga što API radi.
- API: `http://localhost:8000/api`
- API dokumentacija (Swagger/OpenAPI): `http://localhost:8000/api/documentation`
  - Basic Auth: `admin` / `admin` (jedna dijeljena lozinka, konfigurabilno
    preko `SWAGGER_BASIC_USER` / `SWAGGER_BASIC_PASSWORD`) - vidi "Uloge"
    i "Admin panel i API docs" ispod.
- Admin panel (Ticketing modul): `http://localhost:8000/admin/ticketing` -
  Basic Auth protiv **pravog CRM korisnika**: `master@example.com` /
  `password` (seeded). Tri taba: Pregled (metrike), Narudžbe (storno/resend
  fiskalizacije), Logovi (svaki API zahtjev/odgovor, greške crveno).
- Demo korisnik (obična uloga, bez admin pristupa): `demo@example.com` / `password`
- `docker compose up` diže: `app` (migrira pa servira na :8000), `queue-worker`
  (procesira fiskalizaciju), `mysql`, `redis`. MySQL/Redis portovi prema hostu
  su namjerno na `3307`/`6380` (konfigurabilno preko `FORWARD_DB_PORT` /
  `FORWARD_REDIS_PORT`) jer su `3306`/`6379` često već zauzeti lokalno.
- Svi servisi imaju `restart: unless-stopped`. Ovo nije kozmetika:
  Laravel namjerno **gasi cijeli `queue:work` proces** kad neki job
  prekorači svoj `$timeout` (ne može sigurno prekinuti i nastaviti istu
  PHP izvedbu usred posla) i očekuje da ga vanjski supervizor diže natrag
  ([laravel.com/docs/queues#timeouts](https://laravel.com/docs/queues)) -
  Dockerov restart policy je taj supervizor ovdje. Otkriveno uživo: mock
  servis je jednom simulirao "prespor" odgovor (>8s), worker je legitimno
  umro, a bez restart policyja ostao bi mrtav zauvijek i tiho prestao
  obrađivati sve buduće narudžbe - klasičan "radi na mom računalu dok ne
  uhvatiš baš taj rubni slučaj" bug.

Brzi probni tok:

```bash
curl -s localhost:8000/api/events   # javno, bez tokena

TOKEN=$(curl -s -X POST localhost:8000/api/login -H 'Content-Type: application/json' \
  -d '{"email":"demo@example.com","password":"password"}' | jq -r .data.token)

curl -s -X POST localhost:8000/api/events/2/purchase -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' -d '{"quantity":2}'
curl -s localhost:8000/api/orders/1 -H "Authorization: Bearer $TOKEN"   # status fiskalizacije + plaćanje
curl -s localhost:8000/api/users/1 -H "Authorization: Bearer $TOKEN"   # profil + modul podaci
```

### Testovi

```bash
docker compose exec app php artisan test
# ili lokalno, bez Dockera (koristi SQLite in-memory, vidi phpunit.xml):
php artisan test
```

110 testa, fokus na: auth + registracija, CRUD/pretraga korisnika, javno
pregledavanje događaja, **prodaja zadnje ulaznice pod konkurencijom**,
**fiskalizacija se nikad ne šalje dvaput** (uključujući regresiju za
WithoutOverlapping lock koji ne istječe - vidi "Fiskalizacija" ispod),
retry/backoff, **plaćanje - potpis se stvarno provjerava** (test da
krivotvoren payload pada na provjeri), **testne kartice** (uspjeh/odbijena/
istekla/otkazana, Luhn validacija, odbijena kartica ne ostavlja trag),
**kupnja bez računa** (gost, poslovni subjekt, OIB validacija, pristup
narudžbi preko guest_token), **broj karte/barkod/scan** (format koda,
email s kartama se queue-a, karta se može skenirati točno jednom - drugi
scan vraća 409), **request/response logovi** (zapisuju se, greške
označene, lozinka/broj kartice nikad u čitljivom obliku), admin panel i
Swagger docs (Basic Auth), profil koji povlači podatke iz modula, i dimni
test da se UI stranice rendaju.

UI (`public/assets/app.js`) namjerno nema vlastite automatske testove izvan
tog dimnog testa: to je tanak, bezstanišan klijent nad već opsežno testiranim
API-jem - prava logika koju vrijedi testirati (concurrency, idempotencija,
retry) živi u backendu i tamo je pokrivena. Testiranje same interaktivnosti
(klikovi, modali) tražilo bi headless browser (Dusk/Playwright), što je
nesrazmjerno velika infrastruktura za nešto što je samo ručni test harness,
ne dio ocjenjivane isporuke.

## Arhitektura: kako jezgra ne zna da modul postoji

Ovo je bio glavni uvjet zadatka, pa evo konkretno gdje se to vidi u kodu:

1. **`routes/api.php`** (jezgra) sadrži samo `/login`, `/logout`, `/me`,
   `/users`. Nigdje se ne spominje "ticketing" ili "events". Rute modula
   registrira `modules/Ticketing/TicketingServiceProvider::boot()` sam za
   sebe (`Route::middleware('api')->prefix('api')->group(...)`).

2. **Otkrivanje modula je potpuno automatsko, bez ijednog retka za
   uređivanje bilo gdje u jezgri.** Svaki modul nosi vlastiti
   `modules/<Ime>/module.php` koji kaže svoje ime, svoj ServiceProvider,
   (opcionalno) svoj seeder i je li uključen - npr.
   `modules/Ticketing/module.php` ima `'enabled' => env('TICKETING_MODULE_ENABLED', true)`.
   `App\Modules\ModuleManifest` (jezgra) samo skenira `modules/*` direktorij
   tražeći taj file - nigdje u `app/` ne postoji string "Ticketing" ni
   `use Modules\Ticketing\...`. `App\Providers\ModuleServiceProvider` i
   `database/seeders/DatabaseSeeder` zovu `ModuleManifest::enabled()` i
   registriraju/sjeku što god pronađu. Dodavanje drugog, trećeg, N-tog
   modula (npr. Booking) znači: novi folder `modules/Booking` s vlastitim
   `ServiceProvider`-om i `module.php` - gotovo, bez ijedne izmjene u
   `app/` ili bilo kojem dijeljenom config fileu. Ovo je i mehanički
   dokazano u `tests/Feature/ModuleDiscoveryTest.php` (lažni moduli se
   otkrivaju iz privremenog direktorija, uključeni/isključeni se
   razdvajaju, folder bez `module.php` se tiho ignorira). Provjereno i
   uživo tijekom razvoja: ubačen je privremeni `modules/DemoBooking` s
   vlastitom rutom, odmah se pojavio u `route:list`, bez ijedne izmjene
   izvan tog foldera - obrisan nakon provjere.

   Prije je ovo bio jedan red u `config/modules.php` koji se morao ručno
   dodati za svaki modul (`use Modules\Ticketing\...` uvoz u jezgrinom
   config fileu) - radilo je za jedan modul, ali "koliko god modula želiš"
   je tražilo dirati taj dijeljeni file svaki put. Otkrivanje po
   konvenciji to uklanja u potpunosti.

   Uključivanje/isključivanje i dalje radi isto kroz env varijablu, samo
   što je sad odluka u modulovom vlastitom `module.php`, ne u jezgrinom
   config fileu. Provjereno uživo:

   ```bash
   docker compose run --rm -e TICKETING_MODULE_ENABLED=false app \
     php artisan route:list --path=api
   # -> /api/events, /api/orders i sl. jednostavno nestanu, /api/users ostaje
   ```

3. **Profil korisnika** (`GET /api/users/{id}`) vraća osnovne podatke jezgre
   plus sve što dodaju uključeni moduli, preko:
   - `App\Modules\Contracts\ProfileEnricher` - sučelje koje jezgra definira
     (SPI), a modul implementira (`TicketingProfileEnricher`).
   - `App\Modules\ProfileEnricherRegistry` - jezgrin singleton u koji se
     enricheri sami registriraju iz `TicketingServiceProvider::boot()`.
   - `UserController::show()` zna samo za registry, nikad za
     `Modules\Ticketing\*` klase.

4. **Relacija `User -> Order`** nije dodana u `app/Models/User.php` (to bi
   bila izmjena jezgre). Umjesto toga, modul je kači izvana u svom
   `boot()`-u preko `User::resolveRelationUsing('ticketingOrders', ...)` -
   standardna Laravel tehnika za proširivanje tuđeg modela bez diranja
   njegove datoteke.

5. **Tablice modula** su prefiksirane (`ticketing_events`,
   `ticketing_orders`, `ticketing_tickets`) i žive u vlastitim migracijama
   pod `modules/Ticketing/Database/Migrations`. Jedina zavisnost ide jedan
   smjer: modul ima FK na `users` (jezgra), jezgra nema pojma o
   `ticketing_*` tablicama.

Dodavanje sljedećeg modula (npr. Booking) znači: novi folder
`modules/Booking`, vlastiti `ServiceProvider`, vlastiti `module.php`.
Nula izmjena u `app/`, i nula izmjena u bilo kojem dijeljenom config
fileu - `ModuleManifest` ga pronađe sam (vidi sekciju 2 gore).

## Prodaja ulaznica: zašto se ne može prodati više nego što ih ima

`Modules\Ticketing\Services\TicketPurchaseService::purchase()` ne koristi
`SELECT ... FOR UPDATE` ili aplikacijski lock. Umjesto toga, kapacitet i
provjera su **jedan atomičan SQL upit**:

```php
DB::table('ticketing_events')
    ->where('id', $event->id)
    ->whereRaw('tickets_sold + ? <= capacity', [$quantity])
    ->increment('tickets_sold', $quantity);
```

Ovo je jedan `UPDATE ... WHERE ...` koji baza (MySQL i PostgreSQL identično)
izvršava atomično na razini retka - dva istovremena kupca se prirodno
serijaliziraju kroz row-level locking koji baza radi interno za svaki UPDATE.
Kad drugi kupac dođe na red, njegov `WHERE` više ne prolazi pa dobije 0
affected rows i transakcija se prekida s `SoldOutException` (API vraća 409).
Prednost nad eksplicitnim `lockForUpdate()` pristupom: nema rizika od
deadlocka/timeouta pod jakim opterećenjem, kod je kraći i lakše ga je
dokazati ispravnim.

### Testiranje garancije o konkurentnosti

`tests/Feature/Ticketing/TicketPurchaseConcurrencyTest.php` testira ovu
logiku **sekvencijalno** (dva poziva jedan za drugim kad je ostala 1
ulaznica, pa provjera da je `tickets_sold` točno 1, ne 2). Ovo je namjerno,
ne zaobilaženje problema: PHPUnit proces je jednodretven, a SQLite
in-memory baza (koju testovi koriste radi brzine i izolacije od Dockera)
ionako ne podržava stvarne paralelne konekcije. Sekvencijalni test ispravno
dokazuje da je **logika** ispravna (provjera + decrement u jednom upitu); da
je sama **atomičnost** zagarantirana bazom dokazuje treći test u istoj
datoteci koji direktno provjerava da upit vraća 0 affected rows kad nema
dovoljno kapaciteta.

Za stvarni dokaz pod pravom paralelizmom (pravi MySQL, pravi HTTP, pravi
OS-level concurrency), tu je `scripts/concurrency-check.sh`:

```bash
docker compose up -d
./scripts/concurrency-check.sh http://localhost:8000 10
```

Skripta kreira event s kapacitetom 1 i ispali 10 pravih istovremenih HTTP
zahtjeva (bash `&` + `wait`) na `POST /events/{id}/purchase`, pa provjeri da
je točno 1 uspio (201) i da `tickets_sold` nikad ne prijeđe kapacitet.
Testirano lokalno: **1 od 10 uspije, 9 vrati 409, `tickets_sold=1`.**

## Javan pregled događaja

`GET /api/events` i `GET /api/events/{id}` su javni (bez `auth:sanctum`) -
bilo tko može pregledavati ponudu bez računa, kao na svakoj pravoj
prodaji ulaznica. Ovo je odluka na razini modula
(`modules/Ticketing/routes/api.php`), ne izmjena jezgrinog pravila "API
traži prijavu" - `routes/api.php` (jezgra) ostaje netaknut i svaka
jezgrina ruta i dalje traži token. Kupnja, kreiranje eventa i sve oko
narudžbi i dalje traže prijavu (`PublicEventsTest.php`).

UI to odražava: "Događaji" tab je vidljiv i bez prijave; klik na "Kupi"
bez tokena otvara login modal umjesto checkouta.

## Plaćanje: potpisan i verificiran zapis transakcije

Zadatak traži samo simulaciju plaćanja, ali simulacija ovdje ne znači
"postavi status=paid i gotovo" - `SimulatedPaymentGateway` vraća isti
oblik podataka kakav bi vratio pravi gateway/POS: `transaction_id`,
maskiranu karticu, iznos, i **HMAC-SHA256 potpis** preko cijelog payloada.
`PaymentVerifier` zatim neovisno rekomputira taj potpis i uspoređuje ga
(`hash_equals`, timing-safe) prije nego što se narudžbi vjeruje - isti
obrazac kojim se u stvarnosti provjeravaju potpisani webhookovi (Stripe,
PayPal) ili POS potvrde. Sve je spremljeno u `ticketing_payments`
(payload + potpis + rezultat provjere), ne samo krajnji ishod.

```php
// modules/Ticketing/Services/Payment/SimulatedPaymentGateway.php
$payload = ['transaction_id' => ..., 'amount' => ..., 'card_last4' => ..., ...];
$signature = hash_hmac('sha256', json_encode($payload), $secret);

// modules/Ticketing/Services/Payment/PaymentVerifier.php
hash_equals(hash_hmac('sha256', json_encode($payload), $secret), $signature);
```

Testirano i da provjera stvarno nešto hvata, ne samo da postoji
(`PaymentTest::test_a_tampered_payload_fails_signature_verification`) -
promijeni iznos u payloadu nakon potpisivanja i provjera mora pasti.

Zamjena za pravi gateway nije ni binding koji treba dirati - `config('ticketing.payment.gateway')`
(env `TICKETING_PAYMENT_GATEWAY`, default `simulated`) ide kroz
`Modules\Ticketing\Services\Payment\PaymentGatewayFactory`, koja ili
prepozna kratko ime iz svoje interne mape (danas samo `simulated`), ili -
ako vrijednost nije poznato ime - tretira je kao puno ime klase i
razriješi je kroz kontejner. Bilo koja klasa koja implementira
`PaymentGatewayInterface` može se tako odabrati samo promjenom env
varijable, bez diranja `PaymentGatewayFactory`-a, `TicketingServiceProvider`-a,
`TicketPurchaseService`-a ili bilo čega drugog u modulu - sve to zna samo
za `PaymentGatewayInterface`, nikad za konkretnu klasu. Vlastite
vjerodajnice novog gatewaya (API ključ, shop ID...) dobivaju vlastiti
`ticketing.payment.*` config i vlastiti contextual binding u
`TicketingServiceProvider::register()`, isto kako `SimulatedPaymentGateway`
danas dobiva svoj `$secret`. Provjereno uživo tijekom razvoja: privremena
klasa izvan mape, odabrana samo preko `TICKETING_PAYMENT_GATEWAY=Puno\Ime\Klase`,
odmah je obradila pravu kupnju - obrisana nakon provjere. Mehanički
dokazano i u `tests/Feature/Ticketing/PaymentGatewaySwitchTest.php`.

## Plaćanje kao prave stranice (redirect flow) + kupnja bez računa

Klik na "Kupi" ne otvara modal - browser stvarno navigira na `/placanje`
(vidi `routes/web.php` + `router()` u `public/assets/app.js`), isto kao kod
pravih redirect-based gatewaya (Stripe Checkout, WSPay, CorvusPay). Nakon
plaćanja, browser se šalje na `/placanje/uspjeh?order=ID` ili
`/placanje/otkazano?reason=...` - otkazivanje prije plaćanja, rasprodano,
neuspjela verifikacija potpisa i istekla sesija svi vode na istu cancel
stranicu, svaki sa svojim razlogom.

Na `/placanje`, ako posjetitelj nije prijavljen, nudi se izbor:

- **Prijava** - postojeći račun.
- **Registracija** - `POST /api/register` (jezgra, javno) - namjerno
  odvojeno od `POST /api/users`, koji ostaje CRM-operaterska, prijavom
  zaštićena radnja za ručno dodavanje korisnika. Nakon registracije kupac
  je odmah prijavljen (token) i nastavlja kao autentificirani kupac.
- **Nastavi kao gost** - bez lozinke, bez sesije. Traži minimalne podatke:
  ime, prezime, email, broj mobitela, adresa stanovanja - plus, za
  poslovni subjekt, naziv tvrtke i OIB (s pravom MOD 11-10 kontrolnom
  znamenkom - `Modules\Ticketing\Rules\ValidOib`, isti algoritam kao
  Porezna uprava; provjerava samo format, ne postoji li OIB stvarno u
  sustavu Porezne uprave - to bi tražilo poziv na vanjski državni servis).

Gost svejedno dobiva CRM korisnika iza kulisa
(`User::firstOrCreate(['email' => ...], [..., 'password' => Hash::make(Str::random(40))])`
u `OrderController::purchaseAsGuest()`) - lozinka je nasumična i nikad se
ne otkriva, pa se gost ne može njome prijaviti
(`GuestCheckoutTest::test_the_guest_purchase_creates_no_password...`).
Jezgrin princip "korisnik uvijek ostaje isti" (iz izvornog zadatka) time
vrijedi i za kupce koji nikad nisu kreirali račun - isti email pri drugoj
gost-kupnji ponovno koristi istog korisnika, ne stvara duplikat.

Gost nema sesiju da dokaže da je njegova narudžba njegova, pa
`POST /events/{id}/purchase-guest` u odgovoru vraća i `guest_token`
(nasumičan, 40 znakova) - ugrađen u redirect URL
(`/placanje/uspjeh?order=X&guest_token=Y`). `GET /orders/{id}` prihvaća
**ili** prijavljenog vlasnika **ili** ispravan `guest_token` u query
stringu (`hash_equals`, vidi `OrderController::show()`) - ta ruta zato
namjerno nije pod `auth:sanctum` middlewareom, provjera vlasništva radi se
ručno unutra jer postoje dva različita valjana načina da se dokaže.

### Kartica + 3D Secure + testne kartice

Nakon unosa narudžbe (prijavljen ili gost), oba puta vode na isti korak:
unos kartice, pa simulirana 3D Secure potvrda, pa "procesiranje" - vizualno
isti koraci kao na WSPay/CorvusPay/Stripe Checkout dijagramu (banka traži
potvrdu, pa obrada, pa povratak u webshop s ishodom). Broj kartice se
provjerava Luhn checksumom (`Modules\Ticketing\Rules\ValidCardNumber`, isti
standard - ISO/IEC 7812 - koji koristi svaki pravi checkout).

Ishod ne ovisi o slučaju - vodi ga broj kartice, baš kao test mode svakog
pravog gatewaya (ovi konkretni brojevi su Stripeovi javno dokumentirani
testni brojevi, ponovno iskorišteni ovdje jer su već Luhn-validni i mnogi
developeri ih prepoznaju; vidi `stripe.com/docs/testing`):

| Broj kartice | Ishod |
|---|---|
| `4242 4242 4242 4242` | ✅ uspješno plaćanje |
| `4000 0000 0000 0002` | ❌ odbijena kartica |
| `4000 0000 0000 0069` | 📅 istekla kartica |
| `4000 0000 0000 9995` | 🚫 kupac otkazuje autorizaciju |

Svi ostali Luhn-validni brojevi prolaze, **osim** ako je upisan datum
isteka stvarno u prošlosti - `SimulatedPaymentGateway::evaluate()` tada
odbija i njih, ne samo imenovanu testnu karticu, jer prava provjera datuma
mora vrijediti neovisno o posebnim test-brojevima. Odbijena/istekla/
otkazana kartica ne ostavlja trag: cijela `DB::transaction()` u
`TicketPurchaseService::purchase()` se vrati natrag (ulaznica, narudžba,
payment zapis - ništa nije stvoreno), testirano u
`TestCardTest::test_a_declined_card_reserves_no_ticket_and_creates_no_order`.

Klik "Odustani" na 3D Secure ekranu (korisnik stvarno odustane usred
autorizacije, ne čeka test-karticu) vodi na istu cancel stranicu s
razlogom "Kupac je zatvorio prozor autorizacije." - dvije stvari koje
oboje znače "kupac je odustao", ali jedna je UI akcija a druga unaprijed
definiran ishod kartice, pa su obje pokrivene.

## Fiskalizacija: asinkrono, idempotentno, s ograničenim brojem pokušaja

`Modules\Ticketing\Jobs\ReportOrderToFiscalizationJob` se dispatcha
`->afterCommit()` odmah nakon što narudžba uspije - **kupac nikad ne čeka**
na vanjski servis jer taj poziv ide u queue (Redis), obrađuje ga zaseban
`queue-worker` kontejner.

"Ista narudžba nikad nije prijavljena dvaput" je pokriveno na tri nezavisne
razine (svaka brani drugi scenarij kvara):

1. **`ShouldBeUnique`** - dok god je job za tu narudžbu već u redu ili se
   izvršava, drugi dispatch za istu narudžbu se jednostavno odbacuje.
2. **`WithoutOverlapping` middleware** - ako dva workera ipak nekako
   istovremeno pokupe isti order, samo jedan stvarno izvršava `handle()`.
3. **Provjera statusa na početku `handle()`** - ultimativna brana,
   neovisna o queueu: ako je narudžba već `success`, vraćamo se odmah bez
   ikakvog poziva vanjskom servisu. Ovo hvata i slučaj kad netko ručno
   redispatcha job (npr. iz `artisan tinker`), gdje prva dva sloja ne
   pomažu jer više nije riječ o konkurenciji nego o ponovljenom pozivu.
4. **Mock vanjskog servisa je sam po sebi idempotentan** po `order_id`
   (`RandomFiscalizationClient` pamti izdani broj potvrde u cacheu) - čak i
   kad bi sve gore puklonuli, servis bi vratio isti broj potvrde umjesto
   novog. Ovo modelira kako se stvarni fiskalizacijski/payment servisi
   ponašaju uz idempotency key koji šalje klijent.

Retry: `$tries` i `backoff()` čitaju se iz `config/ticketing.php`
(zadano 5 pokušaja, backoff 5/15/30/60/120s). Nakon zadnjeg neuspjelog
pokušaja, `failed()` označava narudžbu kao `fiscalization_status=failed` -
vidljivo na `GET /api/orders/{id}` i na profilu korisnika.

"Spor odgovor" slučaj (`RandomFiscalizationClient` povremeno `sleep(3..12)`
sekundi) pokriven je `$job->timeout` svojstvom (iz konfiga,
`request_timeout_seconds`) - ako poziv predugo traje, queue worker ubija
pokušaj i on se tretira kao običan neuspjeh koji ide u retry. Ovo sam uživo
vidio kroz `docker compose logs queue-worker`: prvi pokušaj FAIL (greška),
drugi je potrajao 6s (spor odgovor) pa DONE (uspjeh), narudžba završila sa
`fiscalization_status=success`, `attempts=2`.

## Opterećenje: kad 10.000 ljudi odjednom hoće kupiti ulaznicu

```bash
docker compose up -d --scale queue-worker=6   # više procesa za fiskalizaciju
./scripts/load-test.sh http://localhost:8000 10000 150
```

Ni jedan pravi alat za load testing (k6, Locust, ab, wrk) ne otvara doslovno
10.000 konekcija u istom trenu - svi kruže fiksni broj "virtualnih
korisnika" kroz veliki broj zahtjeva. Skripta radi isto: `xargs -P 150`
drži 150 curl procesa istovremeno u letu dok ne odradi svih 10.000 zahtjeva
na isti event (`Load Test Arena`, kapacitet 5000) - to je realna i validna
demonstracija "10.000 kupaca", baš kao i doslovan trenutni skok.

Stvarni rezultat jednog pokretanja:

```
201 (bought):            5000
409 (sold out):          4974
dropped at TCP level:    26 (0% - dev-server capacity)
actual application errors: 0
tickets_sold now:        5000 / 5000
PASS: no overselling, no bad responses...
```

Dva nalaza vrijedna spomena:

1. **Nitko nije čekao, nitko nije rušio aplikaciju, kapacitet nikad nije
   prijeđen** - točno ono što zadatak traži. `docker compose logs
   queue-worker` za vrijeme testa pokazuje 6 workera koji kontinuirano
   obrađuju fiskalizaciju u pozadini, povremeno se i sami restartaju
   (očekivano - vidi `$timeout` napomenu ispod), bez utjecaja na kupnju.

2. **~0.3% zahtjeva je "dropano" na TCP razini** (`curl` exit 28/56 - reset
   konekcije/timeout) prije nego što su uopće stigli do Laravela - poznato
   ograničenje `php artisan serve` (PHP-ov ugrađeni dev server, eksplicitno
   nenamijenjen produkcijskom prometu) pod ekstremnim opterećenjem, čak i s
   `PHP_CLI_SERVER_WORKERS=64`. Pravi deploy (php-fpm + nginx, ili Octane)
   ovaj strop nema. Jedanput se dogodilo da je zahtjev na serveru **uspješno
   obrađen** (ulaznica rezervirana) ali je odgovor izgubljen prije nego što
   je kupac saznao - `tickets_sold` je porastao za 5000 dok je `curl`
   zabilježio samo 4999 uspjeha od 201. Ovo nije bug u logici kupnje (baza
   je i dalje točna, kapacitet nikad nije prekoračen), nego pravi, poznati
   distribuirani-sustavi problem: *odgovor se može izgubiti i kad je
   operacija uspjela*. Zato prava plaćanja uvijek traže **idempotency key**
   koji šalje klijent - bez njega, klijent koji ne dobije odgovor pa
   ponovno pošalje isti zahtjev kupuje *drugu* ulaznicu umjesto da dobije
   potvrdu za prvu. `POST /events/{id}/purchase` trenutno nema takav
   mehanizam - vidi "Što bih napravio dalje".

## Uloge (roles)

Svaki CRM korisnik (`users.role`, `App\Enums\UserRole`) ima jednu od
četiri uloge, rangirane nisko-prema-visoko - viša uloga automatski smije
sve što smije i niža (`UserRole::atLeast()`, nikad se ne uspoređuje `===`
izravno):

| Uloga | Smije |
|---|---|
| `user` (default) | Ništa posebno - obična CRM mušterija, koristi samo vlastiti račun preko API-ja. |
| `support` | + Otvoriti admin panel (Pregled, Narudžbe-pregled, Logovi) - samo gledanje. |
| `operator` | + Raditi nešto na admin panelu: stornirati narudžbu, ponovno poslati fiskalizaciju, skenirati ulaznicu na vratima. |
| `master` | + Kreirati i brisati korisnike (`POST`/`DELETE /api/users`) i mijenjati tuđu ulogu. Zadnji master se ne može ni obrisati ni degradirati - vidi "Pretpostavke i namjerno otvorena pitanja". |

Admin panel je zaštićen HTTP Basic Authom koji se **ne provjerava protiv
dijeljene lozinke**, nego protiv pravog CRM korisnika - email kao
username, pravi hash lozinke (`App\Http\Middleware\EnsureBasicAdminAuth`),
uz minimalno `support`. Razriješeni korisnik se veže na `$request`
(`setUserResolver()`), pa dalje iza toga radi isti generički
`App\Http\Middleware\EnsureMinimumRole` (`->middleware('role:operator')`)
koji se koristi i na `auth:sanctum` rutama poput `POST /api/users` -
middleware ne zna niti ga zanima kako je `$request->user()` popunjen,
samo da li ta uloga doseže minimum.

Swagger/API docs **namjerno nisu dio ovog sustava uloga** - to je samo
referentna dokumentacija (read-only), ne operaterska površina gdje bi
akcija trebala biti pripisiva konkretnoj osobi, pa je i dalje jedna
dijeljena HTTP Basic lozinka (`admin`/`admin` po defaultu, mijenja se
preko `SWAGGER_BASIC_USER` / `SWAGGER_BASIC_PASSWORD`,
`App\Http\Middleware\EnsureSwaggerBasicAuth`), neovisna o CRM korisnicima
i njihovim ulogama.

Javna samoregistracija (`POST /api/register`) **nikad** ne čita `role` iz
requesta - rezultat je uvijek obična `user` uloga, bez obzira što netko
pošalje u tijelu zahtjeva (testirano:
`UserApiTest::test_self_registration_can_never_set_a_role`). `role` polje
je prisutno i opcionalno na `POST /api/users` i `PUT /api/users/{user}`
(samo master smije njime rukovati) - name/email/password ostaju jedino
obavezno, isto kao i prije; `role` samo dodaje mogućnost da ga master
odmah postavi, s razumnim defaultom (`user`) kad se izostavi.

Seedani računi za ručno testiranje: `master@example.com` / `password`
(uloga `master`, otvara sve) i `demo@example.com` / `password` (obična
`user` uloga - namjerno ne može proći kroz admin Basic Auth, vidi
`AdminTest::test_admin_dashboard_rejects_a_plain_customer_even_with_the_right_password`).

## Admin panel i API docs

Dvije operaterske površine, obje iza HTTP Basic Auth-a, ali namjerno s
**različitim modelom provjere** (vidi "Uloge" iznad za zašto):

- **`/api/documentation`** - Swagger UI generiran iz `#[OA\...]` atributa
  na kontrolerima (`darkaonline/l5-swagger`). Raw spec (`/docs`) je
  jednako zaštićen - API površina se ne objavljuje javno. Jedna dijeljena
  lozinka (`admin`/`admin` po defaultu, `SWAGGER_BASIC_USER` /
  `SWAGGER_BASIC_PASSWORD`), ne CRM korisnik - dokumentacija je read-only
  referenca, ne traži da akcija bude pripisiva konkretnoj osobi.
- **`/admin/ticketing`** - provjerava pravi CRM račun i njegovu ulogu
  (`App\Http\Middleware\EnsureBasicAdminAuth`), namjerno **neovisno o
  Sanctumu**. Ovdje se stvarno nešto radi (storno, resend, scan) pa svaka
  akcija mora biti pripisiva konkretnom korisniku, ne "tko god je znao
  dijeljenu lozinku".
- **`/admin/ticketing`** - živi unutar Ticketing modula
  (`modules/Ticketing/Http/Controllers/Admin/AdminController.php`),
  registriran iz `TicketingServiceProvider::boot()` - jezgra ni ovdje ne
  zna da modul (ili njegov admin panel) postoji. Dvije stranice:
  - **Pregled** - prihod, prodane ulaznice i raspodjela statusa
    fiskalizacije (uspješno/u obradi/neuspjelo) po događaju i ukupno -
    "koliko je poremećaja bilo" u jednom pogledu.
  - **Narudžbe** - sve narudžbe (filtrirano po događaju/statusu
    fiskalizacije), s dvije akcije. Oba gumba traže `operator` ili više -
    `support` vidi popis, ne može kliknuti (403):
    - **Storniraj** - vraća ulaznice u ponudu
      (`AdminController::cancel()`); ako je narudžba već uspješno
      fiskalizirana, prikazuje upozorenje umjesto da se pretvara da je
      poništila fiskalni zapis (vidi otvoreno pitanje o storno računu
      ispod - ovo ga ne rješava, samo ga ne skriva).
    - **Pošalji ponovno** - ručno redispatcha
      `ReportOrderToFiscalizationJob`. Sigurno za klik na bilo koju
      narudžbu, uključujući već uspješnu: idempotency guard u
      `handle()` (isti koji brani dvostruku prijavu općenito) je taj koji
      sprječava duplu fiskalizaciju, ne admin kontroler - "blagajna"
      (mock + job) stvarno podržava siguran resend, ovo nije gumb koji
      slučajno ne pokvari ništa.
  - **Logovi** - svaki `/api/*` zahtjev/odgovor, redovi s greškom
    (status ≥ 400) vizualno istaknuti crveno, filter "samo greške", i
    tekstualna pretraga (`?q=...`) po ID-u zahtjeva, putanji, IP-u, poruci
    greške ili bilo čemu unutar samog sadržaja request/response tijela.
    Piše ih `App\Http\Middleware\LogApiRequests` - **jezgrin** middleware
    (primijenjen na cijelu `api` grupu u `bootstrap/app.php`, ne na
    Ticketing specifično), pa hvata promet bilo kojeg budućeg modula bez
    da taj modul mora išta napraviti. Admin tab samo čita taj (jezgrin)
    `App\Models\RequestLog` - modul smije ovisiti o jezgrinom modelu
    (isti smjer kao `Order` → `User`), jezgra i dalje ne zna da Ticketing
    (ili njegov admin panel) postoji. Lozinke i broj/CVV kartice se nikad
    ne spremaju u čitljivom obliku (`LogApiRequests::redact()`) -
    testirano u `RequestLoggingTest::test_password_and_card_fields_are_never_stored_in_plain_text`.

    Svaki zahtjev dobiva **jedinstveni ID** (vraća se i kao `X-Request-Id`
    zaglavlje odgovora - korisno za pronalaženje konkretnog poziva kasnije,
    bez obzira pretražuje li se kroz admin ili izvan njega), mjeri se
    **trajanje u milisekundama**, a tijela zahtjeva/odgovora se spremaju
    **u cijelosti**, ne skraćena. U admin prikazu, klik na "Prikaži puni
    request / response" otvara oba tijela kroz jednostavan JSON
    "beautifier" (čisti JS u `logs.blade.php`): tijelo se ponovno
    pretty-printa i bojom razdvaja ključeve/stringove/brojeve/booleane/null,
    a sve što nije valjan JSON (npr. SVG barkod) jednostavno ostaje kao
    običan tekst - bez vanjske biblioteke, samo regex nad već
    HTML-escapanim sadržajem.

    Bitan detalj oko redoslijeda middleware-a: `LogApiRequests` je
    **prepended**, ne appended, na `api` grupu. Appended (kako je prvotno
    bilo), sjedio bi *unutar* Laravelovog vlastitog `SubstituteBindings`
    middleware-a - pa bi 404 od neispravnog ID-a u ruti (route model
    binding ne nađe zapis, baci se prije nego ijedan kontroler uopće
    krene) ili 429 od throttlea prošli kroz pipeline a da ih ovaj
    middleware nikad ne vidi, dakle nikad se ne bi logirali. Prepended,
    `LogApiRequests` omata cijelu grupu i hvata iznimku kroz
    `try { $next($request) } catch`, renderira je identično kako bi je
    renderirao defaultni Laravelov exception handler (`report()` +
    `render()` preko `Illuminate\Contracts\Debug\ExceptionHandler`), i tek
    onda logira rezultat - klijent dobiva bajt-po-bajt isti odgovor kao i
    prije, samo što sada *svaki* zahtjev ostavi trag. Regresijski test:
    `RequestLoggingTest::test_a_404_from_a_failed_route_model_binding_is_still_logged`.

## Ulaznice: broj karte, barkod, provjera na ulazu

Nakon uspješne kupnje: stranica potvrde pokazuje "📧 Ulaznice smo poslali
na {email}" i stvarno šalje email (`Modules\Ticketing\Mail\TicketsPurchased`,
queued - kupac ne čeka slanje maila, isto kao i kod fiskalizacije).
`MAIL_MAILER=log` po defaultu - ništa ne izlazi iz stroja, cijeli
renderirani mail (naslov, barkod, kod ulaznice) završi u
`storage/logs/laravel.log`, dovoljno da se cijeli tok vidi i provjeri
lokalno bez pravog mail servera.

**Provajder emaila je isto modularan, bez da `TicketsPurchased` (ili bilo
što drugo u modulu) zna koji se koristi.** Laravel sam po sebi već radi
ovo kroz svoj mailer-manager (`config/mail.php`) - `Mail::to(...)->queue(...)`
poziv u `TicketPurchaseService::purchase()` ne zna niti ga zanima je li
`MAIL_MAILER` trenutno `log`, `smtp` ili `ses`; to je isti princip kao
`PaymentGatewayFactory` gore (jedna config/env vrijednost bira
implementaciju, pozivni kod ovisi samo o apstrakciji). Zato "da nema
ograničenja": za pravi SMTP relay (Mailtrap, Gmail, vlastiti server)
postavi `MAIL_MAILER=smtp` + `MAIL_HOST`/`MAIL_PORT`/`MAIL_USERNAME`/
`MAIL_PASSWORD`; za AWS SES postavi `MAIL_MAILER=ses` +
`AWS_ACCESS_KEY_ID`/`AWS_SECRET_ACCESS_KEY`/`AWS_DEFAULT_REGION`
(`config/services.php` već ima `ses` blok, `aws/aws-sdk-php` je dodan kao
ovisnost upravo da SES driver stvarno proradi, ne samo da postoji u
configu) - nijedna druga datoteka se ne dira. Provjereno uživo: s lažnim
AWS ključevima i `MAIL_MAILER=ses`/`smtp` mailer se ispravno gradi kao
`Illuminate\Mail\Transport\SesTransport` / `Symfony\...\EsmtpTransport`
umjesto zadanog `LogTransport`-a.

Broj ulaznice (`Modules\Ticketing\Services\TicketCodeGenerator`) je
`{DOGAĐAJ}-{GODINA}-{NASUMIČNI KOD}`, npr. `STANDUPC-2026-7K9XQPM2` -
naziv događaja transliteriran i skraćen, godina iz datuma događaja, a
zadnji dio je 8 nasumičnih znakova (`random_int`, abeceda bez vizualno
sličnih znakova 0/O, 1/I/L - lakše se čita s ispisane karte). Namjerno
NIJE ID retka ulaznice niti išta drugo sekvencijalno: broj koji raste za
jedan (`...-000042`, pa `...-000043`) otkriva uzorak - bilo tko tko vidi
jednu valjanu kartu može pogađati sljedeće. Nasumičan kod to onemogućuje.
Ulaznice se zato kreiraju bulk insertom (kod ne ovisi o ID-u retka).

Taj broj je ujedno i sadržaj barkoda: `GET /api/tickets/{code}/barcode`
(javno, `picqer/php-barcode-generator`, Code128 SVG) - isto načelo kao
pravi ispisani barkod na papirnatoj karti, ne otkriva ništa što inače ne
bi pisalo na njoj. Provjera na ulazu:

```
POST /api/tickets/{code}/scan   (admin.basic + role:operator - operater, ne kupac)
```

Prvi scan vrati `200 {"status":"scanned", ...}` i postavi `scanned_at`;
svaki sljedeći scan iste karte vrati `409 {"status":"already_scanned", ...}`
umjesto da tiho "uspije" opet - to je jedino što jednokratnu kartu stvarno
čini jednokratnom (test:
`TicketScanningTest::test_a_ticket_can_be_scanned_exactly_once`).

## Pretpostavke i namjerno otvorena pitanja

**Što se događa s narudžbama/ulaznicama kad se modul isključi?**
Pretpostavka: isključivanje je samo uklanjanje *funkcionalnosti* (ruta,
profil enrichera), ne i *podataka*. Migracije se ne vraćaju unatrag, tablice
i redovi ostaju netaknuti u bazi - samo više nisu dostupni kroz API dok je
modul isključen, i ponovno se pojave čim se modul uključi. Ovo je u skladu s
kako se feature-flagovi obično ponašaju u poslovnim sustavima (sakrij, ne
uništi), i bitno je za fiskalne/računovodstvene zapise koje ionako ne smiješ
samo tako brisati.

**Što ako se narudžba otkaže dok prijava vanjskom servisu još traje?**
Otkazivanje nije implementirano (nije traženo), ali evo kako bih to
dizajnirao: `handle()` bi uz provjeru `fiscalization_status` provjeravao i
je li narudžba u međuvremenu otkazana, te preskočio poziv ako da. Problem je
teži slučaj: ako je vanjski poziv već u letu ili je već uspio prije nego što
je otkazivanje zabilježeno, nema smisla "pretvarati se" da prijava nije
poslana - u stvarnoj fiskalizaciji (pa i hrvatskoj) to se rješava **storno
računom** kao zasebnim, naknadnim fiskalnim događajem, ne brisanjem
originalnog zapisa. Implementirao bih to kao dodatni job
(`ReportStornoToFiscalizationJob`) koji se dispatcha kad se otkazivanje
dogodi nakon što je `fiscalization_status=success`.

**Dodatno pitanje koje sam primijetio:** migracije za `ticketing_orders` i
`ticketing_tickets` imaju `cascadeOnDelete()` na `user_id`. Brisanje
korisnika iz CRM-a (`DELETE /api/users/{id}`) trenutno tiho briše i njegove
narudžbe/ulaznice u modulu - što je sumnjivo ako fiskalni zapisi imaju
zakonski rok čuvanja. Ostavio sam cascade zbog jednostavnosti u zadanom
vremenu, ali ispravnije rješenje bilo bi: soft-deletes na `User`, i
analogni mehanizam kao `ProfileEnricher` - npr. `UserDeletionGuard`
sučelje koje jezgra poziva prije brisanja ("ima li itko prigovor?") a modul
implementira da vrati grešku ili sam odradi arhiviranje - opet bez da
jezgra zna tko je taj modul.

**Drugo dodatno pitanje koje sam primijetio (i ovo sam popravio, ne samo
zapisao):** uvođenjem uloga otvorio se "zadnji master" problem - kako se
uopće kreira prvi master (kokoš-i-jaje, jer `POST /api/users` već traži
mastera), i što ako se zadnji master obriše ili degradira? Provjereno
uživo tijekom razvoja: prije popravka, **bilo koji** prijavljeni korisnik
(uključujući običnog kupca) mogao je obrisati master račun preko
`DELETE /api/users/{id}` - ta ruta uopće nije imala provjeru uloge. Dva
popravka: `destroy()` je sada Master-only (isti razlog kao i kreiranje -
simetrično), i dodana je provjera da se zadnji master ne može ni obrisati
ni degradirati (`UserController::isLastMaster()`) - bez toga bi CRM mogao
ostati bez ikoga tko smije kreirati ili promicati korisnike, bez puta
natrag osim direktne izmjene baze. Prvi master i dalje mora doći iz
seedera/migracije (nema "postani prvi admin" samoposlužnog toka - to je
namjerna odluka, ne previd: taj tok bi bio trivijalan vektor za
privilege escalation na praznoj bazi).

## Naknadna provjera najboljih praksi

Prolaz kroz projekt tražeći tipične propuste, ne nešto traženo u zadatku
samom - dva su nađena i popravljena (ne samo zapisana):

1. **Nije bilo rate limitinga na `POST /login` i `POST /register`.**
   Provjereno uživo prije popravka: 10 pogrešnih pokušaja prijave zaredom,
   svih 10 je prošlo bez ikakvog ograničenja - klasičan brute-force/
   credential-stuffing vektor na javno dostupnom endpointu. Popravljeno s
   `RateLimiter::for('login'/'register')` u `AppServiceProvider` (5/min,
   `login` ključan po email+IP paru - isti obrazac kao Laravel Fortify,
   da rotacija IP-a ne zaobiđe limit po jednom računu, a da jedan loš
   akter na dijeljenom IP-u ne blokira svakoga drugog). Testirano:
   `AuthTest::test_login_is_rate_limited_after_repeated_failures` i
   analogno za registraciju; uživo potvrđeno - 6. pokušaj vraća `429`.
2. **N+1 upit u `AdminController::dashboard()`.** Petlja je za svaki
   događaj zasebno dohvaćala plaćene narudžbe (`$event->orders()->get()`
   unutar `map()`) umjesto da ih eager-loada jednim upitom. Popravljeno s
   `Event::query()->with(['orders' => ...])`. Regresijski test
   (`AdminTest::test_the_dashboard_does_not_run_a_query_per_event`) broji
   stvarne SQL upite za 3 naspram 15 događaja i traži da ostanu isti broj
   - ne samo da stranica radi, nego da ne postane sporija s rastom baze.

## Što bih napravio dalje s više vremena

- **Idempotency key na `POST /events/{id}/purchase`** - otkriveno load
  testom (vidi gore): klijent bi slao `Idempotency-Key` header, a server bi
  pamtio rezultat po tom ključu (npr. u Redisu, kratkog TTL-a) i na ponovni
  zahtjev s istim ključem vratio identičan odgovor umjesto da kupi drugu
  ulaznicu. Ovo je standardan obrazac za svaki "kupi/plati" endpoint koji
  mora preživjeti izgubljene odgovore, ne samo nišni rubni slučaj.
- ~~Role/permission sloj~~ - dodano (vidi "Uloge" iznad: `user`/`support`/
  `operator`/`master`, rangirano, bez ikakve ovisnosti o Spatie
  permissions - samo jedan enum + dva middlewarea). Ono što bih dodao s
  više vremena: finija granulacija unutar jezgre same (trenutno svaki
  prijavljeni korisnik smije CRUD nad bilo kojim drugim korisnikom osim
  promjene uloge - npr. "samo svoj profil" ili "samo master smije
  brisati korisnike" nije implementirano jer nije bilo eksplicitno
  traženo).
- `UserDeletionGuard` kako je opisano gore.
- Storno/cancel tok za fiskalizaciju kako je opisano gore.
- Stvarni HTTP/payment klijent umjesto `RandomFiscalizationClient` (fiskalizacija
  i dalje samo jedan binding) / `SimulatedPaymentGateway` (plaćanje je već
  config/env promjena, vidi `PaymentGatewayFactory` gore) - ostatak sustava
  se ne mijenja ni za jedno ni za drugo.
- Laravel Horizon umjesto gole `queue:work` za nadzor/metrike queuea u
  produkciji, i php-fpm+nginx umjesto `artisan serve` da nestane i ono
  ~0.3% TCP-drop stropa iz load testa.

## Tehničke napomene

- PHP 8.4 (zadatak traži 8.3+), Laravel 12, MySQL 8.4, Redis (queue +
  cache - potreban zbog atomičnih lockova za `ShouldBeUnique`/
  `WithoutOverlapping`, `database`/`file` cache driver to ne podržava
  pouzdano).
- `composer.lock` je rezoliran s PHP 8.4 pa `symfony/*` paketi traže
  `>=8.4.1` - zato Docker image koristi `php:8.4-cli-alpine`, a ne 8.3.
- Testovi (`phpunit.xml`) namjerno rade na SQLite in-memory + sync queue,
  neovisno o Dockeru - brzo se pokreću i izolirani su, dok Docker okruženje
  (MySQL + Redis) ostaje "istina" za stvarno ponašanje pod opterećenjem
  (vidi `scripts/concurrency-check.sh`).
- `darkaonline/l5-swagger` dodan samo za API docs (vidi "Admin panel i API
  docs") - čisto razvojni alat, ne dodiruje `/api/*` ponašanje.
- "Fer Projekti d.o.o." u zaglavlju/footeru je izmišljen naziv isključivo
  za vizualni identitet ovog demo projekta (lokalno, nejavno) - nisu
  generirani lažni OIB/IBAN/matični broj za tu tvrtku jer bi to značilo
  izmišljanje službenih identifikatora za imenovan subjekt, što izbjegavam
  neovisno o kontekstu.
