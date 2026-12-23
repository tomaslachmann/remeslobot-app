<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\People\Roles\PersonRole;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Arr;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\PriceList;

/*
 * Druhy záznamů šuplíku `people`, `jobs`, `visits` (#862), `memories` (#851) a `price_list` (#294) přes registr, jak je dostane obecné
 * čtení (#843). Kontrakt běží nad každým druhem stejně: stránkuje přes limit (špatný klíč nebo
 * řazení by se u kratšího výpisu neprojevily), hledá, čte adresy zpět a drží izolaci firem.
 * Tabulka testů schválená zakladatelem v #842, řádky 2 a 4.
 */

uses(CleanDatabase::class);

/** Druh => [text hledání, kolik záznamů text najde, kolik jich druh ve firmě A má]. */
const DRAWER_KIND_CASES = [
    'people' => ['novak', 3, 4],
    'jobs' => ['kotel', 3, 4],
    'visits' => ['kotel', 3, 3],
    'memories' => ['kotel', 3, 4],
    'price_list' => ['kotel', 3, 4],
];

dataset('druhy záznamů', array_map(fn (string $kind, array $case) => [$kind, ...$case], array_keys(DRAWER_KIND_CASES), DRAWER_KIND_CASES));

/** Zákazník se jménem a zakázkou u řemeslníka scény. */
function drawerCustomer(Appointments $scene, string $name, string $phone, string $job, ?string $address = null): Appointments
{
    $person = People::create($scene->company, $name, $phone);

    return new Appointments($scene->company, $scene->workerId, $person, Jobs::create($scene->company, $person, $job, $address));
}

/**
 * Firma, kde má řemeslník tři Novákovy, každého se zakázkou na kotel a jednou návštěvou
 * z října; k tomu zákazníka beze jména se zakázkou bez návštěvy ze scény. Dnes je 9. 11. 2026.
 *
 * @return array{scene: Appointments, customers: list<Appointments>, visits: list<string>}
 */
function drawerScene(): array
{
    test()->travelTo(Appointments::at('2026-10-01 10:00'));
    $scene = Appointments::scene();
    $customers = [
        drawerCustomer($scene, 'Adam Novák', '+420777000001', 'Kotel Dejvice', 'Dejvická 5, Praha'),
        drawerCustomer($scene, 'Bedřich Novák', '+420777000002', 'Kotel Břevnov'),
        drawerCustomer($scene, 'Cyril Novák', '+420777000003', 'Kotel Střešovice'),
    ];
    $visits = array_map(fn (Appointments $customer, string $day) => $customer->agreed(Appointments::slot("{$day} 08:00")), $customers, ['2026-10-05', '2026-10-06', '2026-10-07']);
    // Co si Bára pamatuje: o každém Novákovi větu s kotlem a jednu bez něj.
    foreach ([...array_map(fn (Appointments $customer) => 'Kotel má ve sklepě.', $customers), 'Zvonit dvakrát.'] as $index => $text) {
        Memories::remember($scene->company, $text, 'person', $customers[$index % 3]->customerId);
    }
    array_map(fn (string $name) => PriceList::item($scene->company, $name), ['Kotel Vaillant', 'Kotel Bosch', 'Kotel revize', 'Radiátor']); // ceník: tři s kotlem, jedna bez
    test()->travelTo(Appointments::at('2026-11-09 10:00'));

    return ['scene' => $scene, 'customers' => $customers, 'visits' => $visits];
}

/**
 * Druhá firma se stejným řemeslníkem (člen obou firem), svým Novákem, zakázkou na kotel a jeho
 * návštěvou: od firmy A ji dělí jen hranice firmy.
 */
function drawerOtherCompany(Appointments $a): Appointments
{
    test()->travelTo(Appointments::at('2026-10-01 10:00'));
    $scene = Appointments::scene(Companies::create('Novák instalace'), '777999888');
    Companies::addMember($scene->company, (new User)->forceFill(['id' => $a->workerId]));
    $b = drawerCustomer(new Appointments($scene->company, $a->workerId, $scene->customerId, $scene->jobId), 'Zdeněk Novák', '+420777000009', 'Kotel Bubeneč');
    $b->agreed(Appointments::slot('2026-10-08 08:00'));
    Memories::remember($b->company, 'Kotel má na půdě.', 'person', $b->customerId);
    PriceList::item($b->company, 'Kotel Bubeneč');
    test()->travelTo(Appointments::at('2026-11-09 10:00'));

    return $b;
}

/**
 * Čtení přes registr ve firmě scény; nečte-li někdo jiný, pak Bára za řemeslníka scény.
 *
 * @template T
 *
 * @param  Closure(RecordKinds, Actor): T  $read
 * @return T
 */
function inDrawer(Appointments $scene, Closure $read, ?Actor $actor = null): mixed
{
    return CompanyContext::run($scene->company->id, fn () => $read(app(RecordKinds::class), $actor ?? $scene->assistantFor()));
}

/**
 * @param  array<string, mixed>  $filters
 */
function drawerList(Appointments $scene, string $kind, array $filters = [], ?Actor $actor = null): RecordPage
{
    return inDrawer($scene, fn (RecordKinds $kinds, Actor $as) => $kinds->list($kinds->query($kind, $filters), $as), $actor);
}

/**
 * @param  array<string, mixed>  $filters
 */
function drawerSearch(Appointments $scene, string $kind, string $text, array $filters = [], int $limit = 20, ?Actor $actor = null): RecordPage
{
    return inDrawer($scene, fn (RecordKinds $kinds, Actor $as) => $kinds->search(new TextQuery($text), $kinds->query($kind, $filters, limit: $limit), $as), $actor);
}

/**
 * @return array<string, mixed>|null
 */
function drawerRead(Appointments $scene, string $address, ?Actor $actor = null): ?array
{
    return inDrawer($scene, fn (RecordKinds $kinds, Actor $as) => $kinds->read($address, $as), $actor);
}

/**
 * @return list<string>
 */
function drawerAddresses(RecordPage $page): array
{
    return array_map(fn (RecordRow $row) => $row->address->toString(), $page->items);
}

/**
 * @return list<string>
 */
function drawerTitles(RecordPage $page): array
{
    return array_map(fn (RecordRow $row) => $row->title, $page->items);
}

/**
 * Adresy ze všech stránek výpisu po dvou, jak jdou za sebou.
 *
 * @return list<string>
 */
function drawerWalk(Appointments $scene, string $kind, bool $newestFirst, int $total): array
{
    $addresses = [];
    $cursor = null;
    $pages = 0;
    do {
        $page = inDrawer($scene, fn (RecordKinds $kinds, Actor $as) => $kinds->list($kinds->query($kind, [], $newestFirst, 2, $cursor), $as));
        expect(count($page->items))->toBeLessThanOrEqual(2)->and($page->count)->toBe($total);
        $addresses = [...$addresses, ...drawerAddresses($page)];
        $cursor = $page->nextCursor;
    } while ($cursor !== null && ++$pages < 10);

    expect($pages)->toBeGreaterThan(0, "Druh {$kind} se v testu nestránkoval přes limit.");

    return $addresses;
}

it('registr má lidi, zakázky, návštěvy, paměť a ceník a kontrakt běží nad každým druhem', function () {
    $kinds = app(RecordKinds::class);

    expect($kinds->names())->toBe([...array_keys(DRAWER_KIND_CASES), 'invoices', 'costs', 'quotes', 'credit_notes', 'payments', 'outbound_messages', 'notebook', 'agreements', 'papers']) // dokumenty (PapersRecordKindTest), dohody (AgreementsRecordKindTest), zápisník (NotebookRecordKindTest), faktury, náklady, nabídky, dobropisy, platby a odchozí zprávy mají vlastní testy (InvoicesRecordKindTest, CostsRecordKindTest, QuotesRecordKindTest, CreditNotesRecordKindTest, PaymentsRecordKindTest, OutboundMessagesRecordKindTest)
        ->and($kinds->get('people')->filters()->fields())->toBe(['role', 'group', 'order'])
        ->and($kinds->get('jobs')->filters()->fields())->toBe(['person_id', 'status', 'state', 'from', 'to'])
        ->and($kinds->get('visits')->filters()->fields())->toBe(['person_id', 'job_id', 'from', 'to'])
        ->and($kinds->get('memories')->filters()->fields())->toBe(['person_id', 'job_id', 'subject', 'kind', 'from', 'to'])
        ->and($kinds->get('price_list')->filters()->fields())->toBe(['state']);

    foreach (array_keys(DRAWER_KIND_CASES) as $name) { // sčítají se jen faktury a náklady (InvoicesRecordKindTest, CostsRecordKindTest)
        expect($kinds->get($name)->measures())->toBe([])->and($kinds->get($name)->section())->not->toBe('');
    }
});

it('výpis stránkuje přes limit bez duplicit a mezer a každý řádek nese adresu, kterou registr zpět přečte', function (string $kind, string $term, int $found, int $total) {
    ['scene' => $scene] = drawerScene();

    $newest = drawerWalk($scene, $kind, true, $total);
    $oldest = drawerWalk($scene, $kind, false, $total);

    expect($newest)->toHaveCount($total)
        ->and(array_unique($newest))->toHaveCount($total)
        ->and($newest)->toBe(array_reverse($oldest))
        ->and(drawerWalk($scene, $kind, true, $total))->toBe($newest);

    foreach ($newest as $address) {
        expect($address)->toStartWith("{$kind}/")
            ->and(drawerRead($scene, $address)['address'] ?? null)->toBe($address);
    }
})->with('druhy záznamů');

it('hledání vrátí nejvýš limit řádků, počet všech shod a adresy, které jdou přečíst', function (string $kind, string $term, int $found) {
    ['scene' => $scene] = drawerScene();

    $cut = drawerSearch($scene, $kind, $term, limit: 2);
    $all = drawerSearch($scene, $kind, $term);

    expect($cut->items)->toHaveCount(2)
        ->and($cut->count)->toBe($found)
        ->and($cut->nextCursor)->toBeNull()
        ->and($all->items)->toHaveCount($found)
        ->and(array_slice(drawerAddresses($all), 0, 2))->toBe(drawerAddresses($cut))
        ->and(drawerSearch($scene, $kind, 'xyzzy')->toArray())->toBe(['items' => [], 'count' => 0, 'next_cursor' => null]);

    foreach ($all->items as $row) {
        expect($row->kind)->toBe($kind)
            ->and(drawerRead($scene, $row->address->toString())['address'] ?? null)->toBe($row->address->toString());
    }
})->with('druhy záznamů');

it('filtr mimo schéma druhu je odmítnutí, které říká povolená pole', function (string $kind) {
    $kinds = app(RecordKinds::class);
    $fields = implode(', ', $kinds->get($kind)->filters()->fields());

    expect(fn () => $kinds->query($kind, ['colour' => 'red']))->toThrow(Rejection::class, "Povolená pole: {$fields}.")
        ->and(fn () => $kinds->query($kind, [$kinds->get($kind)->filters()->fields()[0] => 'Novák']))->toThrow(Rejection::class, "Povolená pole: {$fields}.");
})->with('druhy záznamů');

it('záznam firmy B hledaný z firmy A se nenajde a read vrátí null', function (string $kind, string $term, int $found, int $total) {
    ['scene' => $a] = drawerScene();
    $b = drawerOtherCompany($a);

    $foreign = drawerAddresses(drawerSearch($b, $kind, $term));
    $listed = drawerList($a, $kind);
    $searched = drawerSearch($a, $kind, $term);

    // Firma B své záznamy má a přečte je; firma A týmž řemeslníkem ne.
    expect($foreign)->not->toBe([])
        ->and($listed->count)->toBe($total)
        ->and($searched->count)->toBe($found)
        ->and(array_intersect($foreign, [...drawerAddresses($listed), ...drawerAddresses($searched)]))->toBe([]);

    foreach ($foreign as $address) {
        expect(drawerRead($b, $address))->not->toBeNull()
            ->and(drawerRead($a, $address))->toBeNull()
            ->and(drawerRead($a, $address, $a->tradesman()))->toBeNull();
    }
})->with('druhy záznamů');

// Dočasný stav: role členů přijdou s #596, do té doby člen vidí lidi a zakázky celé firmy.
it('člen bez role vlastníka hledá lidi a zakázky jako vlastník (do #596)', function (string $kind, string $term, int $found, int $total) {
    ['scene' => $scene] = drawerScene();
    $member = Companies::user();
    Companies::addMember($scene->company, $member, 'member');
    $asMember = Actor::assistantFor($scene->company->id, $member->id);

    $listed = drawerList($scene, $kind, actor: $asMember);
    // Řádek pro aplikaci bez peněz zakázky: ty dostane jen vlastník (#1526, DrawerJobMoneyTest).
    $shown = fn (RecordPage $page): array => array_map(fn (array $row) => Arr::except($row, 'job.money'), inDrawer($scene, fn () => $page->toArray()['items']));
    expect($shown(drawerSearch($scene, $kind, $term, actor: $asMember)))->toBe($shown(drawerSearch($scene, $kind, $term)))
        ->and($shown($listed))->toBe($shown(drawerList($scene, $kind)))
        ->and($listed->count)->toBe($total);

    // Návštěvy u zakázky jsou vždy jen toho, za koho se čte; člen na žádné nebyl.
    $own = ['visits' => true, 'visits_count' => true];
    foreach (drawerAddresses($listed) as $address) {
        $read = drawerRead($scene, $address, $asMember) ?? [];
        expect(array_diff_key($read, $own))->toBe(array_diff_key(drawerRead($scene, $address) ?? [], $own))
            ->and($read['visits'] ?? [])->toBe([])
            ->and($read['visits_count'] ?? 0)->toBe(0);
    }
})->with([
    'people' => ['people', ...DRAWER_KIND_CASES['people']],
    'jobs' => ['jobs', ...DRAWER_KIND_CASES['jobs']],
]);

it('lidé: řádek rozliší stejná jména identifikátorem, filtr role a čtení s adresami zakázek', function () {
    ['scene' => $scene, 'customers' => [$adam]] = drawerScene();
    People::create($scene->company, 'Stavebniny Novák', '+420777000004', [PersonRole::Shop]);
    Jobs::create($scene->company, $adam->customerId, 'Radiátory Dejvice');

    $adamRow = drawerSearch($scene, 'people', 'Adam Novák')->items[0];
    $unnamed = drawerRead($scene, "people/{$scene->customerId}");
    $read = drawerRead($scene, $adamRow->address->toString());

    expect($adamRow->toArray())->toMatchArray(['address' => "people/{$adam->customerId}", 'kind' => 'people', 'title' => 'Adam Novák', 'subtitle' => '+420 777 000 001'])
        ->and($adamRow->toArray()['date'])->toStartWith('2026-10-01T10:00:00+02:00')
        // Člověka beze jména ukáže jeho číslo.
        ->and(drawerTitles(drawerList($scene, 'people')))->toContain('+420 777 123 456')
        ->and($unnamed)->toMatchArray(['name' => null, 'jobs_count' => 1])
        ->and(drawerTitles(drawerList($scene, 'people', ['role' => 'shop'])))->toBe(['Stavebniny Novák'])
        ->and(drawerSearch($scene, 'people', 'novak', ['role' => 'shop'])->count)->toBe(1)
        ->and(drawerList($scene, 'people', ['role' => 'accountant'])->count)->toBe(0)
        ->and($read)->toMatchArray([
            'name' => 'Adam Novák',
            'kind' => 'individual',
            'roles' => ['customer'],
            'identifiers' => [['type' => 'phone', 'value' => '+420 777 000 001']],
            'jobs_count' => 2,
        ])
        ->and(array_column($read['jobs'] ?? [], 'title'))->toEqualCanonicalizing(['Kotel Dejvice', 'Radiátory Dejvice']);

    foreach ($read['jobs'] ?? [] as $job) {
        expect(drawerRead($scene, $job['address'])['customer']['address'] ?? null)->toBe("people/{$adam->customerId}");
    }
});

it('zakázky: hledá i podle adresy místa a jména zákazníka, filtruje zákazníka, stav a období vzniku a čte se s adresami člověka a návštěv', function () {
    ['scene' => $scene, 'customers' => [$adam], 'visits' => [$visit]] = drawerScene();
    $status = Jobs::load($scene->company, $adam->jobId)->status->value;
    $other = $status === 'completed' ? 'lost' : 'completed';

    $row = drawerSearch($scene, 'jobs', 'dejvicka')->items[0];
    $read = drawerRead($scene, $row->address->toString());

    expect(inDrawer($scene, fn () => $row->toArray()))->toMatchArray(['address' => "jobs/{$adam->jobId}", 'title' => 'Kotel Dejvice', 'subtitle' => 'Adam Novák, Dejvická 5, Praha', 'date' => '2026-10-01T10:00:00+02:00'])
        ->and(drawerAddresses(drawerList($scene, 'jobs', ['person_id' => $adam->customerId])))->toBe(["jobs/{$adam->jobId}"])
        ->and(drawerAddresses(drawerList($scene, 'jobs', ['person_id' => $adam->customerId, 'status' => $status])))->toBe(["jobs/{$adam->jobId}"])
        ->and(drawerList($scene, 'jobs', ['person_id' => $adam->customerId, 'status' => $other])->count)->toBe(0)
        ->and(drawerSearch($scene, 'jobs', 'kotel', ['person_id' => $adam->customerId])->count)->toBe(1)
        // Jméno zákazníka zakázku najde také (#906), a filtry platí dál.
        ->and(drawerAddresses(drawerSearch($scene, 'jobs', 'adam novak')))->toBe(["jobs/{$adam->jobId}"])
        // Tři Novákové podle jména a zakázka zákazníka beze jména podle názvu „Koupelna Nováková“.
        ->and(drawerSearch($scene, 'jobs', 'novak')->count)->toBe(4)
        ->and(drawerSearch($scene, 'jobs', 'novak', ['person_id' => $adam->customerId])->count)->toBe(1)
        // Zakázky vznikly 1. 10. 2026 v pásmu firmy; oba dny období jsou včetně.
        ->and(drawerList($scene, 'jobs', ['from' => '2026-10-01', 'to' => '2026-10-01'])->count)->toBe(4)
        ->and(drawerList($scene, 'jobs', ['from' => '2026-10-02'])->count)->toBe(0)
        ->and(drawerList($scene, 'jobs', ['to' => '2026-09-30'])->count)->toBe(0)
        ->and(drawerList($scene, 'jobs', ['from' => '2026-10-02', 'to' => '2026-09-30'])->count)->toBe(0)
        ->and($read)->toMatchArray([
            'title' => 'Kotel Dejvice',
            'status' => $status,
            'job_site_address' => 'Dejvická 5, Praha',
            'created_at' => '2026-10-01T10:00:00+02:00',
            'customer' => ['address' => "people/{$adam->customerId}", 'name' => 'Adam Novák', 'short_name' => null, 'initial' => null, 'name_forms' => null],
            'contacts' => [],
            'visits_count' => 1,
            'visits' => [['address' => "visits/{$visit}", 'starts_at' => '2026-10-05T08:00:00+02:00', 'ends_at' => '2026-10-05T09:00:00+02:00']],
        ])
        // Místnost zákazníka dostává jen aplikace (#912); Bára ji při čtení záznamu nevidí.
        ->and($read)->not->toHaveKey('room_id')
        ->and(drawerRead($scene, "visits/{$visit}")['job']['address'] ?? null)->toBe("jobs/{$adam->jobId}");
});

it('zakázky: jistá shoda ve jménu zákazníka předběhne novější zakázku, jejíž název je jen podobný', function () {
    ['scene' => $scene, 'customers' => [$adam]] = drawerScene();
    $dvorak = drawerCustomer($scene, 'Jan Dvořák', '+420777000004', 'Koupelna Vinohrady');
    test()->travelTo(Appointments::at('2026-11-10 10:00'));
    $similar = Jobs::create($scene->company, $adam->customerId, 'Plot Dvořáček');

    // Bez skóre vztahu by rozhodla jen podobnost názvu a novější zakázka by byla první.
    expect(drawerAddresses(drawerSearch($scene, 'jobs', 'Dvořák')))->toBe(["jobs/{$dvorak->jobId}", "jobs/{$similar}"]);
});

it('návštěvy: řádek je jeden termín i u vícedenní práce a adresa je visits/{uuid} termínu', function () {
    ['scene' => $scene, 'customers' => [$adam]] = drawerScene();
    test()->travelTo(Appointments::at('2026-10-08 10:00'));
    $work = Appointments::id($adam->hold($adam->tradesman(), [Appointments::slot('2026-10-12 09:00', 120), Appointments::slot('2026-10-13 09:00', 120)], AppointmentKind::Work));
    Appointments::ok($adam->confirm($adam->customer(), $work));

    // Po prvním dni práce už návštěva je, i když druhý den teprve přijde.
    test()->travelTo(Appointments::at('2026-10-12 18:00'));
    expect(drawerAddresses(drawerList($scene, 'visits', ['job_id' => $adam->jobId])))->toContain("visits/{$work}");

    test()->travelTo(Appointments::at('2026-11-09 10:00'));
    $listed = drawerList($scene, 'visits', ['job_id' => $adam->jobId]);

    expect($listed->count)->toBe(2)
        ->and($listed->items[0]->toArray())->toBe(['address' => "visits/{$work}", 'kind' => 'visits', 'title' => 'Kotel Dejvice', 'subtitle' => 'Adam Novák, Dejvická 5, Praha', 'date' => '2026-10-12T09:00:00+02:00'])
        ->and(drawerList($scene, 'visits', ['from' => '2026-10-13', 'to' => '2026-10-13'])->count)->toBe(1)
        ->and(drawerRead($scene, "visits/{$work}"))->toBe([
            'address' => "visits/{$work}",
            'kind' => 'work',
            'starts_at' => '2026-10-12T09:00:00+02:00',
            'ends_at' => '2026-10-13T11:00:00+02:00',
            'parts' => [
                ['starts_at' => '2026-10-12T09:00:00+02:00', 'ends_at' => '2026-10-12T11:00:00+02:00'],
                ['starts_at' => '2026-10-13T09:00:00+02:00', 'ends_at' => '2026-10-13T11:00:00+02:00'],
            ],
            'job' => ['address' => "jobs/{$adam->jobId}", 'title' => 'Kotel Dejvice', 'job_site_address' => 'Dejvická 5, Praha'],
            'customer' => ['address' => "people/{$adam->customerId}", 'name' => 'Adam Novák'],
        ]);
});

it('návštěvy: filtruje zákazníka, zakázku a období a hledá i podle jména zákazníka a adresy', function () {
    ['scene' => $scene, 'customers' => [$adam, $bedrich], 'visits' => [$first, $second, $third]] = drawerScene();
    $addresses = fn (array $filters) => drawerAddresses(drawerList($scene, 'visits', $filters));

    expect($addresses([]))->toBe(["visits/{$third}", "visits/{$second}", "visits/{$first}"])
        ->and($addresses(['person_id' => $adam->customerId]))->toBe(["visits/{$first}"])
        ->and($addresses(['job_id' => $bedrich->jobId]))->toBe(["visits/{$second}"])
        ->and($addresses(['person_id' => $adam->customerId, 'job_id' => $bedrich->jobId]))->toBe([])
        // Oba dny období jsou včetně, v pásmu firmy.
        ->and($addresses(['from' => '2026-10-06', 'to' => '2026-10-06']))->toBe(["visits/{$second}"])
        ->and($addresses(['from' => '2026-10-06']))->toBe(["visits/{$third}", "visits/{$second}"])
        ->and($addresses(['to' => '2026-10-05']))->toBe(["visits/{$first}"])
        ->and($addresses(['from' => '2026-10-07', 'to' => '2026-10-05']))->toBe([])
        // Shody stejné síly jdou od nejnovější návštěvy.
        ->and(drawerAddresses(drawerSearch($scene, 'visits', 'Novák')))->toBe(["visits/{$third}", "visits/{$second}", "visits/{$first}"])
        ->and(drawerAddresses(drawerSearch($scene, 'visits', 'dejvicka')))->toBe(["visits/{$first}"])
        ->and(drawerSearch($scene, 'visits', 'novak', ['from' => '2026-10-06', 'person_id' => $bedrich->customerId])->count)->toBe(1);
});

it('návštěvy: jen proběhlé domluvené termíny toho, za koho se čte; bez uživatele prázdná stránka', function () {
    ['scene' => $scene, 'customers' => [$adam, $bedrich], 'visits' => $visits] = drawerScene();
    $future = $adam->agreed(Appointments::slot('2026-11-12 08:00'));
    $pending = $adam->held($adam->tradesman(), Appointments::slot('2026-11-13 08:00'));
    // Kolega ve firmě má vlastní návštěvu u Bedřicha.
    test()->travelTo(Appointments::at('2026-10-01 10:00'));
    $colleague = Companies::user();
    Companies::addMember($scene->company, $colleague);
    $theirs = (new Appointments($scene->company, $colleague->id, $bedrich->customerId, $bedrich->jobId))->agreed(Appointments::slot('2026-10-09 08:00'));
    // Domluvený termín, který řemeslník před jeho časem zrušil, návštěva není.
    $cancelled = $adam->agreed(Appointments::slot('2026-10-20 08:00'));
    Appointments::ok($adam->cancel($adam->tradesman(), $cancelled));
    test()->travelTo(Appointments::at('2026-11-09 10:00'));
    $asColleague = Actor::tradesman($scene->company->id, $colleague->id);

    expect(drawerAddresses(drawerList($scene, 'visits')))->toEqualCanonicalizing(array_map(fn (string $id) => "visits/{$id}", $visits))
        ->and(drawerRead($scene, "visits/{$future}"))->toBeNull()
        ->and(drawerRead($scene, "visits/{$pending}"))->toBeNull()
        ->and(drawerRead($scene, "visits/{$cancelled}"))->toBeNull()
        ->and(drawerRead($scene, "visits/{$theirs}"))->toBeNull()
        ->and(drawerAddresses(drawerList($scene, 'visits', actor: $asColleague)))->toBe(["visits/{$theirs}"])
        ->and(drawerRead($scene, "visits/{$theirs}", $asColleague)['address'] ?? null)->toBe("visits/{$theirs}");

    // Čtení zakázky nese návštěvy jen toho, za koho se čte: kolegovu návštěvu na téže zakázce ne.
    $jobVisits = fn (?Actor $actor = null) => array_column(drawerRead($scene, "jobs/{$bedrich->jobId}", $actor)['visits'] ?? ['x'], 'address');

    expect($jobVisits())->toBe(["visits/{$visits[1]}"])
        ->and(drawerRead($scene, "jobs/{$bedrich->jobId}"))->toMatchArray(['visits_count' => 1])
        ->and($jobVisits($asColleague))->toBe(["visits/{$theirs}"]);

    // TODO(#596): kdo za žádného uživatele nejedná, návštěvy zatím nevidí.
    foreach ([$scene->system(), $scene->assistant(), $scene->customer()] as $nobody) {
        expect(drawerList($scene, 'visits', actor: $nobody)->toArray())->toBe(['items' => [], 'count' => 0, 'next_cursor' => null])
            ->and(drawerList($scene, 'visits', ['person_id' => $adam->customerId, 'from' => '2026-10-01'], $nobody)->count)->toBe(0)
            ->and(drawerSearch($scene, 'visits', 'kotel', actor: $nobody)->toArray())->toBe(['items' => [], 'count' => 0, 'next_cursor' => null])
            ->and(drawerRead($scene, "visits/{$visits[0]}", $nobody))->toBeNull()
            ->and(drawerRead($scene, "jobs/{$bedrich->jobId}", $nobody))->toMatchArray(['title' => 'Kotel Břevnov', 'visits_count' => 0, 'visits' => []]);
    }
});

it('zakázka čte nejvýš dvacet nejnovějších návštěv a řekne, kolik jich je', function () {
    test()->travelTo(Appointments::at('2026-08-31 10:00'));
    $scene = Appointments::scene();
    $days = array_values(array_filter(array_map(fn (int $day) => Appointments::at('2026-09-01 08:00')->addDays($day), range(0, 29)), fn ($at) => $at->isWeekday()));
    $ids = array_map(fn ($at) => $scene->agreed(Appointments::slot($at->format('Y-m-d H:i'))), $days);
    test()->travelTo(Appointments::at('2026-11-09 10:00'));

    $read = drawerRead($scene, "jobs/{$scene->jobId}");

    expect(count($ids))->toBe(22)
        ->and($read['visits_count'] ?? null)->toBe(22)
        ->and(array_column($read['visits'] ?? [], 'address'))->toBe(array_map(fn (string $id) => "visits/{$id}", array_slice(array_reverse($ids), 0, 20)));
});

it('člověk čte nejvýš dvacet nejnovějších zakázek; shody stejné síly jdou u lidí podle jména a u zakázek od nejnovější', function () {
    test()->travelTo(Appointments::at('2026-10-01 10:00'));
    $scene = Appointments::scene();
    $zita = People::create($scene->company, 'Zita Malá', '+420777000011');
    $alena = People::create($scene->company, 'Alena Malá', '+420777000012');
    $jobs = [];
    foreach (range(1, 22) as $minute) {
        test()->travelTo(Appointments::at('2026-10-01 10:00')->addMinutes($minute));
        $jobs[] = Jobs::create($scene->company, $zita, "Kotel {$minute}");
    }
    Jobs::run($scene->company, new AddJobContact($jobs[0], $alena, 'sousedka'));
    $newest = array_map(fn (string $id) => "jobs/{$id}", array_slice(array_reverse($jobs), 0, 20));
    $read = drawerRead($scene, "people/{$zita}");

    expect($read['jobs_count'] ?? null)->toBe(22)
        ->and(array_column($read['jobs'] ?? [], 'address'))->toBe($newest)
        ->and(drawerAddresses(drawerSearch($scene, 'jobs', 'kotel')))->toBe($newest)
        ->and(drawerTitles(drawerSearch($scene, 'people', 'malá')))->toBe(['Alena Malá', 'Zita Malá'])
        // Kontaktní osoba zakázky nese adresu člověka.
        ->and(drawerRead($scene, "jobs/{$jobs[0]}")['contacts'] ?? null)->toBe([['address' => "people/{$alena}", 'name' => 'Alena Malá', 'note' => 'sousedka']]);
});

it('období je v pásmu firmy: zakázka i návštěva půl hodiny po místní půlnoci patří do nového dne', function () {
    // 1. 10. 2026 v 00:30 v Praze je 30. 9. ve 22:30 UTC.
    test()->travelTo(Appointments::at('2026-10-01 00:30'));
    $scene = Appointments::scene();
    $hours = [['00:00', '16:00']];
    CompanyActions::run($scene->company, new SetCalendarSettings([1 => $hours, 2 => $hours, 3 => $hours, 4 => $hours, 5 => $hours], Appointments::SURVEY_MINUTES, null));
    $visit = $scene->agreed(Appointments::slot('2026-10-06 00:30'));
    test()->travelTo(Appointments::at('2026-11-09 10:00'));

    expect(drawerAddresses(drawerList($scene, 'jobs', ['from' => '2026-10-01'])))->toBe(["jobs/{$scene->jobId}"])
        ->and(drawerAddresses(drawerList($scene, 'jobs', ['from' => '2026-10-01', 'to' => '2026-10-01'])))->toBe(["jobs/{$scene->jobId}"])
        ->and(drawerList($scene, 'jobs', ['to' => '2026-09-30'])->count)->toBe(0)
        ->and(inDrawer($scene, fn () => drawerList($scene, 'jobs')->items[0]->toArray()['date']))->toBe('2026-10-01T00:30:00+02:00')
        ->and(drawerAddresses(drawerList($scene, 'visits', ['from' => '2026-10-06'])))->toBe(["visits/{$visit}"])
        ->and(drawerAddresses(drawerList($scene, 'visits', ['from' => '2026-10-06', 'to' => '2026-10-06'])))->toBe(["visits/{$visit}"])
        ->and(drawerList($scene, 'visits', ['to' => '2026-10-05'])->count)->toBe(0)
        ->and(drawerList($scene, 'visits')->items[0]->toArray()['date'])->toBe('2026-10-06T00:30:00+02:00');
});
