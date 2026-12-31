<?php

use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Briefs\BriefSide;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\People\Actions\NamePerson;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Users\AccessTokens;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\ApiContract;
use Tests\Support\Appointments;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\Quotes;
use Tests\Support\Rooms;
use Tests\Support\Users\SignIns;

/*
 * Šev 1 (#912): obsah přihrádek pro aplikaci. Výpis a čtení jdou přes registr druhů, takže platí
 * firma z požadavku i hranice druhu. Zakázky se dělí na rozdělané a hotové; ztracené a zrušené
 * jsou pod hotovými (zakladatel 10. 11. 2026) a řadí se podle data, nikdy podle důležitosti.
 */

const DRAWER_RECORDS_PHONE = '+420777000111';

beforeEach(function () {
    $this->travelTo('2026-11-02 09:00:00');
    ['token' => $this->token, 'company' => $this->company, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
    $this->customer = People::create($this->firm, 'Jana Horáková', DRAWER_RECORDS_PHONE);
});

/** Výpis záznamů druhu přihlášeného řemeslníka. */
function drawerRecords(mixed $test, array $query, ?string $token = null, ?string $company = null): TestResponse
{
    return $test->withToken($token ?? $test->token)->getJson('/api/companies/'.($company ?? $test->company).'/drawer/records?'.http_build_query($query));
}

/** Zakázka zákaznice ze scény založená o den později než předchozí, případně posunutá do stavu. */
function drawerRecordsJob(mixed $test, string $title, ?JobStatus $status = null, ?CloseReason $reason = null): string
{
    $test->travel(1)->days();
    $job = Jobs::create($test->firm, $test->customer, $title, 'Na Ořechovce 14, Praha');
    if ($status !== null) {
        expect(Jobs::run($test->firm, new AdvanceJobStatus($job, $status, $reason))->ok())->toBeTrue();
    }

    return $job;
}

/** Kalendář firmy Po–Pá 8–16, aby šly termíny nabízet a podržet; termíny zakázky `$job` zákaznice ze scény. */
function drawerRecordsCalendar(mixed $test, string $job): Appointments
{
    $hours = [['08:00', '16:00']];
    CompanyActions::run($test->firm, new SetCalendarSettings([1 => $hours, 2 => $hours, 3 => $hours, 4 => $hours, 5 => $hours], Appointments::SURVEY_MINUTES, null));

    return new Appointments($test->firm, $test->user->id, $test->customer, $job);
}

/**
 * Pět zakázek od nejstarší: poptávka, probíhající, dokončená, ztracená a zrušená.
 *
 * @return array{enquiry: string, running: string, completed: string, lost: string, cancelled: string}
 */
function drawerRecordsJobs(mixed $test): array
{
    $jobs = [
        'enquiry' => drawerRecordsJob($test, 'Podlaha 2026'),
        'running' => drawerRecordsJob($test, 'Pokládka vinylu', JobStatus::InProgress),
        'completed' => drawerRecordsJob($test, 'Koupelna 2024', JobStatus::Completed),
        'lost' => drawerRecordsJob($test, 'Plot', JobStatus::Lost, CloseReason::Price),
        'cancelled' => drawerRecordsJob($test, 'Kuchyň', JobStatus::Agreed),
    ];
    expect(Jobs::run($test->firm, new AdvanceJobStatus($jobs['cancelled'], JobStatus::Cancelled, CloseReason::CustomerCancelled))->ok())->toBeTrue();

    return $jobs;
}

it('rozdělané jsou zakázky, které ještě běží, hotové všechny ostatní včetně ztracených a zrušených; od nejnovější', function () {
    $jobs = drawerRecordsJobs($this);

    $open = drawerRecords($this, ['kind' => 'jobs', 'filters' => ['state' => 'open']])->assertOk();
    $closed = drawerRecords($this, ['kind' => 'jobs', 'filters' => ['state' => 'closed']])->assertOk();
    $all = drawerRecords($this, ['kind' => 'jobs'])->assertOk();

    expect($open->json('items.*.address'))->toBe(["jobs/{$jobs['running']}", "jobs/{$jobs['enquiry']}"])
        ->and($open->json('items.*.status'))->toBe(['in_progress', 'enquiry'])
        ->and($open->json('count'))->toBe(2)
        ->and($closed->json('items.*.address'))->toBe(["jobs/{$jobs['cancelled']}", "jobs/{$jobs['lost']}", "jobs/{$jobs['completed']}"])
        ->and($closed->json('items.*.status'))->toBe(['cancelled', 'lost', 'completed'])
        ->and($closed->json('count'))->toBe(3)
        ->and($all->json('count'))->toBe(5)
        ->and($open->json('items.0'))->toBe([
            'address' => "jobs/{$jobs['running']}",
            'kind' => 'jobs',
            'title' => 'Pokládka vinylu',
            'subtitle' => 'Jana Horáková, Na Ořechovce 14, Praha',
            'date' => '2026-11-04T10:00:00+01:00',
            'status' => 'in_progress',
            'initial' => null,
            'origin' => null,
            'job' => [
                'customer' => ['address' => "people/{$this->customer}", 'name' => 'Jana Horáková', 'short_name' => null, 'initial' => null, 'name_forms' => null],
                'sentence' => null,
                'progress' => null,
                'quoted_at' => null,
                'muted' => false,
                'money' => ['currency' => 'CZK', 'quote' => null, 'paid_hellers' => 0],
            ],
        ])
        ->and($open->json('next_cursor'))->toBeNull();
    ApiContract::matches($open, 'GET', '/companies/{company}/drawer/records');
});

it('stav filtru jde složit s ostatními filtry zakázek', function () {
    $jobs = drawerRecordsJobs($this);
    $other = People::create($this->firm, 'Petr Svoboda', '+420777000222');
    Jobs::create($this->firm, $other, 'Svobodova terasa');

    $mine = drawerRecords($this, ['kind' => 'jobs', 'filters' => ['state' => 'open', 'person_id' => $this->customer]])->assertOk();
    $contradiction = drawerRecords($this, ['kind' => 'jobs', 'filters' => ['state' => 'open', 'status' => 'lost']])->assertOk();

    expect($mine->json('items.*.address'))->toBe(["jobs/{$jobs['running']}", "jobs/{$jobs['enquiry']}"])
        ->and($contradiction->json('count'))->toBe(0);
});

it('výpis stránkuje kurzorem: stránky na sebe navazují, nic se neopakuje ani nevynechá', function () {
    $created = [];
    foreach (range(1, 21) as $number) {
        $created[] = 'jobs/'.drawerRecordsJob($this, "Zakázka {$number}");
    }

    $first = drawerRecords($this, ['kind' => 'jobs', 'filters' => ['state' => 'open']])->assertOk();
    $second = drawerRecords($this, ['kind' => 'jobs', 'filters' => ['state' => 'open'], 'cursor' => $first->json('next_cursor')])->assertOk();

    expect($first->json('items'))->toHaveCount(20)
        ->and($first->json('count'))->toBe(21)
        ->and([...$first->json('items.*.address'), ...$second->json('items.*.address')])->toBe(array_reverse($created))
        ->and($second->json('next_cursor'))->toBeNull();
    ApiContract::matches($second, 'GET', '/companies/{company}/drawer/records');
});

it('odmítne druh, který šuplík nemá, filtr, který druh nemá, i kurzor z jiného dotazu', function (array $query, string $code) {
    drawerRecordsJobs($this);

    $response = drawerRecords($this, $query)->assertUnprocessable();

    expect($response->json('code'))->toBe($code);
})->with([
    'neznámý druh' => [['kind' => 'warranties'], 'unknown_record_kind'],
    'filtr jiného druhu' => [['kind' => 'jobs', 'filters' => ['role' => 'customer']], 'invalid_record_filter'],
    'filtr, který nemá žádný druh' => [['kind' => 'jobs', 'filters' => ['colour' => 'red']], 'invalid_record_filter'],
    'hodnota, která není text' => [['kind' => 'jobs', 'filters' => ['state' => ['open']]], 'invalid_record_filter'],
    'filtry bez jmen polí' => [['kind' => 'jobs', 'filters' => ['open']], 'invalid_record_filter'],
    'hodnota mimo výčet' => [['kind' => 'jobs', 'filters' => ['state' => 'done']], 'invalid_record_filter'],
    'cizí kurzor' => [['kind' => 'jobs', 'cursor' => 'abc.def'], 'invalid_record_cursor'],
]);

it('finance vidí jen vlastník: členovi je výpis odmítnutí records_owner_only s větou pro člověka, ne pokyn pro model (#52 B2)', function (string $kind) {
    $memberToken = SignIns::newUser($this);
    Companies::addMember($this->firm, (new User)->forceFill(['id' => (string) app(AccessTokens::class)->userId($memberToken)]), 'member');

    drawerRecords($this, ['kind' => $kind])->assertOk()->assertJsonPath('count', 0);
    expect(drawerRecords($this, ['kind' => $kind], $memberToken)->assertUnprocessable()->json())->toBe(['code' => 'records_owner_only', 'message' => 'Tohle vidí jen vlastník firmy.'])
        ->and(drawerRecords($this, ['kind' => 'jobs'], $memberToken)->assertOk()->json('count'))->toBe(0);
})->with(['invoices', 'quotes', 'costs', 'payments', 'credit_notes', 'documents']);

it('druh bez stavu má v řádku stav prázdný', function () {
    $people = drawerRecords($this, ['kind' => 'people'])->assertOk();

    expect($people->json('items.0'))->toMatchArray(['address' => "people/{$this->customer}", 'kind' => 'people', 'status' => null]);
    ApiContract::matches($people, 'GET', '/companies/{company}/drawer/records');
});

it('celá zakázka nese stav, zákazníka, kontakty, návštěvy toho, kdo čte, a místnost zákazníka, jakmile napsal', function () {
    $job = drawerRecordsJob($this, 'Podlaha 2026');
    $path = "/api/companies/{$this->company}/drawer/records/jobs/{$job}";
    $husband = People::create($this->firm, 'Karel Horák', '+420777000444');
    expect(Jobs::run($this->firm, new AddJobContact($job, $husband, 'Manžel, je doma dopoledne.'))->ok())->toBeTrue();
    $visit = drawerRecordsCalendar($this, $job)->agreed(Appointments::slot('2026-11-04 08:00'));
    $this->travelTo(Appointments::at('2026-11-05 10:00'));

    $silent = $this->withToken($this->token)->getJson($path)->assertOk();
    $room = Rooms::sms($this->firm, DRAWER_RECORDS_PHONE)->roomId;
    $read = $this->withToken($this->token)->getJson($path)->assertOk();

    expect($silent->json('room_id'))->toBeNull()
        ->and($read->json())->toBe([
            'address' => "jobs/{$job}",
            'title' => 'Podlaha 2026',
            'status' => Jobs::load($this->firm, $job)->status->value,
            'close_reason' => null,
            'close_note' => null,
            'job_site_address' => 'Na Ořechovce 14, Praha',
            'created_at' => '2026-11-03T10:00:00+01:00',
            'customer' => ['address' => "people/{$this->customer}", 'name' => 'Jana Horáková', 'short_name' => null, 'initial' => null, 'name_forms' => null],
            'sentence' => null,
            'progress' => ['day' => 1, 'days' => 1, 'next_at' => null],
            'quoted_at' => null,
            'muted' => false,
            'contacts' => [['address' => "people/{$husband}", 'name' => 'Karel Horák', 'note' => 'Manžel, je doma dopoledne.']],
            'visits_count' => 1,
            'visits' => [['address' => "visits/{$visit}", 'starts_at' => '2026-11-04T08:00:00+01:00', 'ends_at' => '2026-11-04T09:00:00+01:00']],
            'room_id' => $room,
            'work_balance' => ['basis' => 'with_vat', 'currency' => 'CZK', 'invoiced_hellers' => 0, 'costs_hellers' => 0, 'remaining_hellers' => 0, 'nothing_invoiced' => true, 'complete' => true, 'gaps' => [], 'other_currencies' => []],
            'money' => ['currency' => 'CZK', 'quote' => null, 'paid_hellers' => 0],
            'handover_protocol' => null,
        ]);
    ApiContract::matches($silent, 'GET', '/companies/{company}/drawer/records/jobs/{job}');
    ApiContract::matches($read, 'GET', '/companies/{company}/drawer/records/jobs/{job}');
});

it('zákazník v detailu zakázky nese tvary jména od modelu stejně jako místnost; bez nich jsou prázdné a nic se neodvozuje', function () {
    $named = People::create($this->firm, 'Jana Horáková', '+420777000601');
    People::run($this->firm, new NamePerson($named, null, ['short_name' => 'Horáková', 'initial' => 'H', 'genitive' => 'Horákové', 'dative' => 'Horákové', 'accusative' => 'Horákovou', 'instrumental' => 'Horákovou']));
    $job = Jobs::create($this->firm, $named, 'Podlaha 2026');
    $unnamed = drawerRecordsJob($this, 'Koupelna 2026');

    $read = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer/records/jobs/{$job}")->assertOk();
    $without = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer/records/jobs/{$unnamed}")->assertOk();
    $room = $this->withToken($this->token)->getJson('/api/companies/'.$this->company.'/rooms/'.Rooms::sms($this->firm, '+420777000601')->roomId)->assertOk();

    expect($read->json('customer.short_name'))->toBe('Horáková')
        ->and($read->json('customer.name_forms.instrumental'))->toBe('Horákovou')
        ->and($read->json('customer.short_name'))->toBe($room->json('person.short_name'))
        ->and($read->json('customer.name_forms'))->toEqual($room->json('person.name_forms'))
        ->and($without->json('customer'))->toMatchArray(['short_name' => null, 'initial' => null, 'name_forms' => null]);
    ApiContract::matches($read, 'GET', '/companies/{company}/drawer/records/jobs/{job}');
});

it('detail zakázky pro aplikaci zápis poptávky nenese: ten je jen pro Báru ve čtení zakázky (#1197 část 2B, review #1234 L1)', function () {
    $job = drawerRecordsJob($this, 'Podlaha 2026');
    expect(Jobs::run($this->firm, new KeepEnquiryBrief($job, 'Vinyl do obýváku, zápis pro Báru.', 'Plocha neznámá.', BriefSide::Customer))->ok())->toBeTrue();

    $read = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer/records/jobs/{$job}")->assertOk();
    $list = drawerRecords($this, ['kind' => 'jobs'])->assertOk();

    expect($read->json())->not->toHaveKey('enquiry_brief')
        ->and($read->getContent())->not->toContain('zápis pro Báru')
        ->and($list->getContent())->not->toContain('zápis pro Báru');
    ApiContract::matches($read, 'GET', '/companies/{company}/drawer/records/jobs/{job}');
});

it('věta stavu: na tahu je řemeslník, pak zákazník s časem termínu, pak s nabídkou; jinde a u uzavřené zakázky žádná, výpis i detail stejně', function () {
    $jobs = [
        'enquiry' => drawerRecordsJob($this, 'Podlaha 2026'),
        'quoted' => drawerRecordsJob($this, 'Koupelna 2026', JobStatus::Quoted),
        'proposed' => drawerRecordsJob($this, 'Obhlídka kuchyně', JobStatus::Quoted),
        'held' => drawerRecordsJob($this, 'Terasa', JobStatus::Quoted),
        'lost' => drawerRecordsJob($this, 'Plot', JobStatus::Quoted),
        'completed' => drawerRecordsJob($this, 'Koupelna 2024', JobStatus::Completed),
    ];
    // Řemeslník nabídl čas, zákazník ho ještě nepotvrdil; zákazník si čas podržel a čeká se na řemeslníka.
    $proposed = drawerRecordsCalendar($this, $jobs['proposed']);
    $proposed->held($proposed->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $held = drawerRecordsCalendar($this, $jobs['held']);
    // Nabídnutá zakázka s časem u zákazníka je „Navrženo“; když zároveň něco čeká na řemeslníka, má přednost on.
    $held->held($held->customer(), Appointments::slot('2026-11-12 09:00'));
    $held->held($held->tradesman(), Appointments::slot('2026-11-16 09:00'));
    $lost = drawerRecordsCalendar($this, $jobs['lost']);
    $lost->held($lost->customer(), Appointments::slot('2026-11-13 09:00'));
    expect(Jobs::run($this->firm, new AdvanceJobStatus($jobs['lost'], JobStatus::Lost, CloseReason::CustomerUnresponsive))->ok())->toBeTrue();

    $list = drawerRecords($this, ['kind' => 'jobs'])->assertOk();
    $rows = array_column($list->json('items'), 'job', 'address');
    $details = array_map(fn (string $job) => $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer/records/jobs/{$job}")->assertOk()->json('sentence'), $jobs);

    expect(array_map(fn (string $job) => $rows["jobs/{$job}"]['sentence'], $jobs))->toBe([
        'enquiry' => null,
        'quoted' => 'waiting_on_customer',
        'proposed' => 'proposed',
        'held' => 'waiting_on_you',
        'lost' => null,
        'completed' => null,
    ])
        ->and($details)->toBe(array_map(fn (string $job) => $rows["jobs/{$job}"]['sentence'], $jobs));
    ApiContract::matches($list, 'GET', '/companies/{company}/drawer/records');
});

it('řádek zakázky nese zákazníka pro avatar a větu: adresu, iniciálu, krátké jméno a pády od modelu, bez nich prázdné; detail stejně', function () {
    $named = People::create($this->firm, 'Jana Nováková', '+420777000611');
    People::run($this->firm, new NamePerson($named, null, ['short_name' => 'Nováková', 'initial' => 'N', 'genitive' => 'Novákové', 'dative' => 'Novákové', 'accusative' => 'Novákovou', 'instrumental' => 'Novákovou']));
    $job = Jobs::create($this->firm, $named, 'Podlaha 2026');
    $unnamed = drawerRecordsJob($this, 'Koupelna 2026');

    $list = drawerRecords($this, ['kind' => 'jobs'])->assertOk();
    $rows = array_column($list->json('items'), 'job', 'address');
    $read = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer/records/jobs/{$job}")->assertOk();

    // Tvary jména jsou v databázi jako JSON bez pořadí klíčů, proto `toEqual`.
    expect($rows["jobs/{$job}"]['customer'])->toEqual([
        'address' => "people/{$named}",
        'name' => 'Jana Nováková',
        'short_name' => 'Nováková',
        'initial' => 'N',
        'name_forms' => ['genitive' => 'Novákové', 'dative' => 'Novákové', 'accusative' => 'Novákovou', 'instrumental' => 'Novákovou'],
    ])
        ->and($rows["jobs/{$unnamed}"]['customer'])->toBe(['address' => "people/{$this->customer}", 'name' => 'Jana Horáková', 'short_name' => null, 'initial' => null, 'name_forms' => null])
        ->and($read->json('customer'))->toEqual($rows["jobs/{$job}"]['customer']);
    ApiContract::matches($list, 'GET', '/companies/{company}/drawer/records');
});

it('firma A nedostane nic z firmy B: ani výpisem, ani čtením, ani přes ID firmy B', function () {
    $mine = drawerRecordsJob($this, 'Podlaha 2026');
    ['token' => $foreignToken, 'company' => $foreign] = CompanyDetailsApi::owner($this);
    $theirs = Jobs::create(Companies::find($foreign), People::create(Companies::find($foreign), 'Cizí Zákazník', '+420777000333'), 'Cizí zakázka');

    expect(drawerRecords($this, ['kind' => 'jobs'])->assertOk()->json('items.*.address'))->toBe(["jobs/{$mine}"])
        ->and(drawerRecords($this, ['kind' => 'jobs'], $foreignToken, $foreign)->assertOk()->json('items.*.address'))->toBe(["jobs/{$theirs}"]);
    drawerRecords($this, ['kind' => 'jobs'], company: $foreign)->assertNotFound();
    $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer/records/jobs/{$theirs}")->assertNotFound();
    $this->withToken($this->token)->getJson("/api/companies/{$foreign}/drawer/records/jobs/{$theirs}")->assertNotFound();
    $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer/records/jobs/".Str::uuid7())->assertNotFound();
});

it('výpis čte totéž co Bára: co druh záznamu nedrží, aplikace nedostane', function () {
    Memories::remember($this->firm, 'Zvonit dvakrát, mají psa.', 'person', $this->customer);
    $forgotten = Memories::id(Memories::remember($this->firm, 'Klíče jsou pod rohožkou.', 'person', $this->customer));
    Memories::forget($this->firm, $forgotten);

    $memories = drawerRecords($this, ['kind' => 'memories'])->assertOk();

    expect($memories->json('count'))->toBe(1)
        ->and($memories->json('items.*.address'))->not->toContain("memories/{$forgotten}");
});

it('dlaždice Zakázky nese počet rozdělaných, Lidé počet všech lidí, Doklady počet faktur a nabídek, Dny počet dnů s věcmi, Ceník počet položek, Peníze počet otevřených faktur, Dohody počet platných dohod, Co udělala Bára počet kroků', function () {
    $entry = fn (): TestResponse => $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer")->assertOk();
    $counts = fn (TestResponse $response): array => array_column(array_filter($response->json('sections'), fn (array $section) => array_key_exists('count', $section)), 'count', 'name');

    $empty = $entry();
    drawerRecordsJobs($this);
    $busy = $entry();

    // Registrace dá firmě výchozí dohody o samostatnosti v termínech a o částce, splatnosti a položkách faktury (#1791, #1930, #635), o zprávách (#2023), o odpovědích zákazníkům (#1446), o dokumentech (#2288), o potvrzení přijetí, o připomínání nabídek (#56) a o volitelných činnostech (#2538, #2540).
    $agreements = count(app(DefaultAgreements::class)->forNewCompany());
    expect($counts($empty))->toBe(['people' => 1, 'jobs' => 0, 'documents' => 0, 'money' => 0, 'days' => 0, 'notebook' => 0, 'price_list' => 0, 'agreements' => $agreements, 'step_log' => 0])
        ->and($counts($busy))->toBe(['people' => 1, 'jobs' => 2, 'documents' => 0, 'money' => 0, 'days' => 0, 'notebook' => 0, 'price_list' => 0, 'agreements' => $agreements, 'step_log' => 0]);
    ApiContract::matches($busy, 'GET', '/companies/{company}/drawer');
});

it('výpis „Vše“ (kind=documents) nese faktury a nabídky s počtem, next_cursor a polem document; dlaždice Doklady počet', function () {
    $invoice = DocumentDrafts::create($this->firm, job: DocumentDrafts::job($this->firm));
    expect(CompanyActions::run($this->firm, new IssueDocumentContent($invoice, lumpSum: 237500))->ok())->toBeTrue();
    $this->travel(1)->minutes();
    $quote = Quotes::create($this->firm, '777555666');
    expect(Quotes::run($this->firm, SendQuote::direct($quote, 1))->ok())->toBeTrue();

    $page = drawerRecords($this, ['kind' => 'documents'])->assertOk();
    $tile = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer")->assertOk();

    expect($page->json('count'))->toBe(2)
        ->and($page->json())->toHaveKey('next_cursor')
        ->and($page->json('next_cursor'))->toBeNull()
        ->and($page->json('items.*.address'))->toBe(["quotes/{$quote}", "invoices/{$invoice}"])
        ->and($page->json('items.0.document'))->toBe(['summary' => 'Jan Novák, 7 000 Kč', 'date' => ['kind' => 'valid_until', 'day' => '2026-12-05'], 'revision_no' => 1, 'sent_at' => '2026-11-02T10:01:00+01:00'])
        ->and($page->json('items.1.document'))->toBe(['summary' => 'Jan Novák, 2 375 Kč, zbývá 2 375 Kč', 'date' => ['kind' => 'due', 'day' => '2026-11-16']])
        ->and(array_column($tile->json('sections'), 'count', 'name')['documents'])->toBe(2);
    ApiContract::matches($page, 'GET', '/companies/{company}/drawer/records');
    ApiContract::matches($tile, 'GET', '/companies/{company}/drawer');
});

/** Člověk ze scény s tvary jména od modelu (#458). */
function drawerRecordsNamed(mixed $test, string $name, string $phone, string $short, string $initial, array $roles = [PersonRole::Customer]): string
{
    $person = People::create($test->firm, $name, $phone, $roles);
    People::run($test->firm, new NamePerson($person, null, ['short_name' => $short, 'initial' => $initial, 'genitive' => "{$short}a", 'dative' => "{$short}ovi", 'accusative' => "{$short}a", 'instrumental' => "{$short}em"]));

    return $person;
}

it('zákazníci a ostatní dělí lidi podle role: kdo roli zákazníka nemá, je mezi ostatními', function () {
    $shop = People::create($this->firm, 'Podlahy Kubín', '+420777000501', [PersonRole::Shop]);
    $both = People::create($this->firm, 'Tonda Liška', '+420777000502', [PersonRole::Colleague, PersonRole::Customer]);
    $bare = People::create($this->firm, 'Bez Role', '+420777000503', []);

    $customers = drawerRecords($this, ['kind' => 'people', 'filters' => ['group' => 'customers']])->assertOk();
    $others = drawerRecords($this, ['kind' => 'people', 'filters' => ['group' => 'others']])->assertOk();

    expect($customers->json('items.*.address'))->toEqualCanonicalizing(["people/{$this->customer}", "people/{$both}"])
        ->and($customers->json('count'))->toBe(2)
        ->and($others->json('items.*.address'))->toEqualCanonicalizing(["people/{$shop}", "people/{$bare}"])
        ->and($others->json('count'))->toBe(2);
    ApiContract::matches($others, 'GET', '/companies/{company}/drawer/records');
});

it('lidé jdou abecedně podle příjmení v českém řazení, člověk bez jména na konci, a stránky na sebe navazují', function () {
    $novak = drawerRecordsNamed($this, 'Pavel Novák', '+420777000601', 'Novák', 'N');
    $cerna = drawerRecordsNamed($this, 'Alena Černá', '+420777000602', 'Černá', 'Č');
    $chalupa = drawerRecordsNamed($this, 'Ondřej Chalupa', '+420777000603', 'Chalupa', 'Ch');
    $dvorak = drawerRecordsNamed($this, 'Jan Dvořák', '+420777000604', 'Dvořák', 'D');
    $nameless = People::create($this->firm, null, '+420777000605');
    // Jana Horáková ze scény tvary od modelu nemá: řadí se celým jménem, pod J.
    $order = ["people/{$cerna}", "people/{$dvorak}", "people/{$chalupa}", "people/{$this->customer}", "people/{$novak}", "people/{$nameless}"];

    $whole = drawerRecords($this, ['kind' => 'people', 'filters' => ['order' => 'alphabetical']])->assertOk();

    expect($whole->json('items.*.address'))->toBe($order)
        ->and($whole->json('items.0.initial'))->toBe('Č')
        ->and($whole->json('items.5.initial'))->toBeNull();
    ApiContract::matches($whole, 'GET', '/companies/{company}/drawer/records');

    foreach (range(7, 25) as $number) {
        People::create($this->firm, "Zzz {$number}", '+4207770007'.str_pad((string) $number, 2, '0', STR_PAD_LEFT));
    }
    $first = drawerRecords($this, ['kind' => 'people', 'filters' => ['order' => 'alphabetical']])->assertOk();
    $second = drawerRecords($this, ['kind' => 'people', 'filters' => ['order' => 'alphabetical'], 'cursor' => $first->json('next_cursor')])->assertOk();
    $addresses = [...$first->json('items.*.address'), ...$second->json('items.*.address')];

    expect($first->json('items'))->toHaveCount(20)
        ->and($first->json('count'))->toBe(25)
        ->and($addresses)->toHaveCount(25)
        ->and(array_unique($addresses))->toHaveCount(25)
        ->and(array_slice($addresses, 24))->toBe(["people/{$nameless}"]);
});

it('celý člověk nese tvary jména, zakázky se stavem a místnost, jakmile napsal', function () {
    $named = drawerRecordsNamed($this, 'Pavel Novák', '+420777000701', 'Novák', 'N');
    $job = Jobs::create($this->firm, $named, 'Koupelna 2024', 'Na Ořechovce 14, Praha');
    expect(Jobs::run($this->firm, new AdvanceJobStatus($job, JobStatus::Completed))->ok())->toBeTrue();
    $open = Jobs::create($this->firm, $named, 'Podlaha 2026');
    $path = "/api/companies/{$this->company}/drawer/records/people/{$named}";

    $silent = $this->withToken($this->token)->getJson($path)->assertOk();
    $room = Rooms::sms($this->firm, '+420777000701')->roomId;
    $read = $this->withToken($this->token)->getJson($path)->assertOk();

    // Tvary jména jsou v databázi jako JSON bez pořadí klíčů, proto `toEqual`.
    expect($silent->json('room_id'))->toBeNull()
        ->and($read->json())->toEqual([
            'address' => "people/{$named}",
            'name' => 'Pavel Novák',
            'short_name' => 'Novák',
            'initial' => 'N',
            'name_forms' => ['genitive' => 'Nováka', 'dative' => 'Novákovi', 'accusative' => 'Nováka', 'instrumental' => 'Novákem'],
            'identifier' => '+420 777 000 701',
            'kind' => 'individual',
            'roles' => ['customer'],
            'identifiers' => [['type' => 'phone', 'value' => '+420 777 000 701']],
            'unverified_contacts' => [],
            'contact_refused' => false,
            'billing' => null,
            'created_at' => '2026-11-02T10:00:00+01:00',
            'jobs_count' => 2,
            'jobs' => [
                ['address' => "jobs/{$open}", 'title' => 'Podlaha 2026', 'status' => 'enquiry', 'state' => 'open', 'job_site_address' => null, 'money' => ['currency' => 'CZK', 'quote' => null, 'paid_hellers' => 0]],
                ['address' => "jobs/{$job}", 'title' => 'Koupelna 2024', 'status' => 'completed', 'state' => 'closed', 'job_site_address' => 'Na Ořechovce 14, Praha', 'money' => ['currency' => 'CZK', 'quote' => null, 'paid_hellers' => 0]],
            ],
            'room_id' => $room,
        ]);
    ApiContract::matches($silent, 'GET', '/companies/{company}/drawer/records/people/{person}');
    ApiContract::matches($read, 'GET', '/companies/{company}/drawer/records/people/{person}');
});

it('člověk bez jména a tvarů má v detailu i řádku prázdné jméno a iniciálu, ukáže se identifikátorem', function () {
    $nameless = People::create($this->firm, null, '+420777000801');

    $read = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer/records/people/{$nameless}")->assertOk();

    expect($read->json())->toMatchArray(['name' => null, 'short_name' => null, 'initial' => null, 'name_forms' => null, 'identifier' => '+420 777 000 801']);
    ApiContract::matches($read, 'GET', '/companies/{company}/drawer/records/people/{person}');
});

it('člověka z firmy B firma A nepřečte: čtení přes ID firmy B je 404', function () {
    ['token' => $foreignToken, 'company' => $foreign] = CompanyDetailsApi::owner($this);
    $theirs = People::create(Companies::find($foreign), 'Cizí Zákazník', '+420777000901');

    $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer/records/people/{$theirs}")->assertNotFound();
    $this->withToken($this->token)->getJson("/api/companies/{$foreign}/drawer/records/people/{$theirs}")->assertNotFound();
    $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer/records/people/".Str::uuid7())->assertNotFound();
    $this->withToken($foreignToken)->getJson("/api/companies/{$foreign}/drawer/records/people/{$theirs}")->assertOk();
});

it('řádek paměti nese původ, řádek člověka iniciálu; paměť o člověku jde vypsat filtrem', function () {
    $named = drawerRecordsNamed($this, 'Pavel Novák', '+420777001001', 'Novák', 'N');
    $memory = Memories::id(Memories::remember($this->firm, 'Zvonit dvakrát, mají psa.', 'person', $named, origin: 'from_customer'));

    $memories = drawerRecords($this, ['kind' => 'memories', 'filters' => ['person_id' => $named]])->assertOk();
    $people = drawerRecords($this, ['kind' => 'people', 'filters' => ['order' => 'alphabetical']])->assertOk();

    expect($memories->json('items.*.address'))->toBe(["memories/{$memory}"])
        ->and($memories->json('items.0.origin'))->toBe('from_customer')
        ->and(collect($people->json('items'))->firstWhere('address', "people/{$named}")['initial'])->toBe('N');
    ApiContract::matches($memories, 'GET', '/companies/{company}/drawer/records');
});
