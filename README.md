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
- Demo korisnik: `demo@example.com` / `password`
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
TOKEN=$(curl -s -X POST localhost:8000/api/login -H 'Content-Type: application/json' \
  -d '{"email":"demo@example.com","password":"password"}' | jq -r .data.token)

curl -s localhost:8000/api/events -H "Authorization: Bearer $TOKEN"
curl -s -X POST localhost:8000/api/events/2/purchase -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' -d '{"quantity":2}'
curl -s localhost:8000/api/orders/1 -H "Authorization: Bearer $TOKEN"   # status fiskalizacije
curl -s localhost:8000/api/users/1 -H "Authorization: Bearer $TOKEN"   # profil + modul podaci
```

### Testovi

```bash
docker compose exec app php artisan test
# ili lokalno, bez Dockera (koristi SQLite in-memory, vidi phpunit.xml):
php artisan test
```

23 testa, fokus na: auth (uključujući regresiju za 500 bez Accept headera -
vidi "Napomene" ispod), CRUD/pretraga korisnika, **prodaja zadnje ulaznice
pod konkurencijom**, **fiskalizacija se nikad ne šalje dvaput**, retry/backoff,
profil koji povlači podatke iz modula, i dimni test da se UI stranica renda.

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

2. **Uključivanje/isključivanje modula** je jedan red u `config/modules.php`,
   kontroliran s `TICKETING_MODULE_ENABLED` env varijablom.
   `App\Providers\ModuleServiceProvider` (jezgra) samo čita tu listu i
   registrira što god je u njoj - ne zna i ne smije znati da "Ticketing"
   postoji. Provjereno uživo:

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
`modules/Booking`, vlastiti `ServiceProvider`, jedan red u
`config/modules.php`. Nula izmjena u `app/`.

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

## Što bih napravio dalje s više vremena

- Role/permission sloj (trenutno: svaki prijavljeni korisnik smije sve -
  CRUD nad korisnicima, kreiranje eventova). Nije traženo u zadatku, pa
  nisam dodavao Spatie permissions da ne nadogradim opseg bez potrebe.
- `UserDeletionGuard` kako je opisano gore.
- Storno/cancel tok za fiskalizaciju kako je opisano gore.
- Stvarni HTTP klijent umjesto `RandomFiscalizationClient` - zamjena je
  jedan red u `TicketingServiceProvider::register()` (binding na
  `FiscalizationClientInterface`), ostatak sustava se ne mijenja.
- Laravel Horizon umjesto gole `queue:work` za nadzor/metrike queuea u
  produkciji.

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
