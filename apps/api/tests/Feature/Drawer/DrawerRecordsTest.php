<?php

use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\Appointments;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\Rooms;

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
    'neznámý druh' => [['kind' => 'invoices'], 'unknown_record_kind'],
    'filtr jiného druhu' => [['kind' => 'jobs', 'filters' => ['role' => 'customer']], 'invalid_record_filter'],
    'filtr, který nemá žádný druh' => [['kind' => 'jobs', 'filters' => ['colour' => 'red']], 'invalid_record_filter'],
    'hodnota, která není text' => [['kind' => 'jobs', 'filters' => ['state' => ['open']]], 'invalid_record_filter'],
    'filtry bez jmen polí' => [['kind' => 'jobs', 'filters' => ['open']], 'invalid_record_filter'],
    'hodnota mimo výčet' => [['kind' => 'jobs', 'filters' => ['state' => 'done']], 'invalid_record_filter'],
    'cizí kurzor' => [['kind' => 'jobs', 'cursor' => 'abc.def'], 'invalid_record_cursor'],
]);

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
    $hours = [['08:00', '16:00']];
    CompanyActions::run($this->firm, new SetCalendarSettings([1 => $hours, 2 => $hours, 3 => $hours, 4 => $hours, 5 => $hours], Appointments::SURVEY_MINUTES, null));
    $visit = (new Appointments($this->firm, $this->user->id, $this->customer, $job))->agreed(Appointments::slot('2026-11-04 08:00'));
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
            'customer' => ['address' => "people/{$this->customer}", 'name' => 'Jana Horáková'],
            'contacts' => [['address' => "people/{$husband}", 'name' => 'Karel Horák', 'note' => 'Manžel, je doma dopoledne.']],
            'visits_count' => 1,
            'visits' => [['address' => "visits/{$visit}", 'starts_at' => '2026-11-04T08:00:00+01:00', 'ends_at' => '2026-11-04T09:00:00+01:00']],
            'room_id' => $room,
        ]);
    ApiContract::matches($silent, 'GET', '/companies/{company}/drawer/records/jobs/{job}');
    ApiContract::matches($read, 'GET', '/companies/{company}/drawer/records/jobs/{job}');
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

it('dlaždice Zakázky nese počet rozdělaných a Ceníku počet položek (viz DrawerPriceListTest), ostatní přihrádky údaj nemají', function () {
    $entry = fn (): TestResponse => $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer")->assertOk();
    $counts = fn (TestResponse $response): array => array_column(array_filter($response->json('sections'), fn (array $section) => array_key_exists('count', $section)), 'count', 'name');

    $empty = $entry();
    drawerRecordsJobs($this);
    $busy = $entry();

    expect($counts($empty))->toBe(['jobs' => 0, 'price_list' => 0])
        ->and($counts($busy))->toBe(['jobs' => 2, 'price_list' => 0]);
    ApiContract::matches($busy, 'GET', '/companies/{company}/drawer');
});
