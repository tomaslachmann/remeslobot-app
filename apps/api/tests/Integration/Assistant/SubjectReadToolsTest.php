<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Gate\CustomerScope\CustomerScopeStep;
use App\Domain\Assistant\Tools\JobStatus\JobStatusTool;
use App\Domain\Assistant\Tools\OpenJobs\OpenJobsTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Company\Company;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobLookup;
use App\Domain\Jobs\JobStatus;
use App\Domain\Rooms\Room;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\Turns;
use Tests\Support\CistaDatabaze;
use Tests\Support\CompanyActions;
use Tests\Support\Firmy;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Čtecí nástroje subjektu `open_jobs` a `job_status` (#345, část 4c; zakladatel 4. 11. 2026:
 * „Nástroje open_jobs + job_status“, „Jen customer a phone“): zákazník je vždy zákazník místnosti
 * tahu, nikdy argument modelu, čtení běží pod RLS firmy tahu, výsledek je v obalu se zdrojem
 * a místnost bez člověka dá prázdný výsledek. Zakázku jiného zákazníka odmítne brána.
 */

uses(CistaDatabaze::class);

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

/** Místnost zákazníka (vznikla jeho první zprávou). */
function readRoom(Company $company, string $personId): string
{
    return (string) CompanyContext::run($company->id, fn () => Room::query()->where('person_id', $personId)->value('id'));
}

/**
 * Tah zákazníka v místnosti `$room`, ve kterém model zavolá `$tool` se vstupem `$input` (nebo
 * odpověď z closure, která se vyhodnotí až v tahu); vrátí výstup volání.
 */
function readTurn(Company $company, string $room, string $tool, array|Closure $input = []): ToolOutcome
{
    $call = $input instanceof Closure
        ? fn () => Reply::withToolCall($tool, $input(), id: 'call_read')
        : Reply::withToolCall($tool, $input, id: 'call_read');
    FakeModel::swap([$call, Reply::withText('Předám to.')]);
    Turns::run($company, $room);

    return RecordingDecision::output('call_read');
}

/** Obal výsledku čtení: `{source, body}`. */
function readBody(ToolOutcome $outcome): mixed
{
    $result = json_decode($outcome->text, true, flags: JSON_THROW_ON_ERROR);

    expect($outcome->isError)->toBeFalse()
        ->and(array_keys($result))->toBe(['source', 'body']);

    return $result['body'];
}

it('open_jobs vrátí aktuální otevřené zakázky zákazníka tahu v obalu se zdrojem, ne zakázky jiného zákazníka ani uzavřené', function () {
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();
    $closed = Jobs::create($scene->company, $scene->customerId, 'Starý kotel');
    Appointments::ok(CompanyActions::run($scene->company, new OverrideJobStatus($closed, JobStatus::Lost, 1, CloseReason::CustomerRejected)));
    // Zakázka, která vznikne až v tahu: seznam ve vrstvě 5 je ze začátku tahu, nástroj čte aktuálně.
    $later = null;

    $outcome = readTurn($scene->company, readRoom($scene->company, $scene->customerId), OpenJobsTool::NAME, function () use ($scene, $other, &$later) {
        $later = Jobs::create($scene->company, $scene->customerId, 'Nová dlažba');

        // Argument modelu zákazníka neurčí.
        return ['customer_id' => $other->customerId, 'person_id' => $other->customerId];
    });

    expect(json_decode($outcome->text, true)['source'])->toBe(OpenJobsTool::NAME)
        ->and(readBody($outcome))->toBe([
            ['id' => $scene->jobId, 'title' => 'Koupelna Nováková', 'status' => 'enquiry'],
            ['id' => $later, 'title' => 'Nová dlažba', 'status' => 'enquiry'],
        ])
        ->and($outcome->text)->not->toContain($other->jobId);
});

it('open_jobs v místnosti bez člověka vrátí prázdný seznam', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $customer = (string) Rooms::sms($a, '+420777123456', 'Dobrý den.')->senderPersonId;
    Jobs::create($a, $customer);
    $room = (string) Rooms::sms($a, null, 'Jak to vypadá s mou zakázkou?')->roomId;

    expect(readBody(readTurn($a, $room, OpenJobsTool::NAME)))->toBe([]);
});

it('job_status vrátí zakázku zákazníka tahu v tvaru open_jobs s jejími termíny', function () {
    $scene = Appointments::scene();
    $appointment = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));

    $outcome = readTurn($scene->company, readRoom($scene->company, $scene->customerId), JobStatusTool::NAME, ['job_id' => $scene->jobId]);

    expect(json_decode($outcome->text, true)['source'])->toBe(JobStatusTool::NAME)
        ->and(readBody($outcome))->toBe([
            'id' => $scene->jobId,
            'title' => 'Koupelna Nováková',
            'status' => 'enquiry',
            'appointments' => [[
                'id' => $appointment,
                'state' => $scene->load($appointment)->state->value,
                'parts' => [['starts_at' => '2026-11-11T08:00:00+00:00', 'ends_at' => '2026-11-11T09:00:00+00:00']],
            ]],
        ]);
});

it('job_status zakázky jiného zákazníka odmítne brána a nástroj nic nepřečte', function () {
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();

    $outcome = readTurn($scene->company, readRoom($scene->company, $scene->customerId), JobStatusTool::NAME, ['job_id' => $other->jobId]);

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toContain(CustomerScopeStep::OTHER_CUSTOMER)
        ->and($outcome->text)->not->toContain('Koupelna');
});

it('job_status neznámé zakázky vrátí modelu instruktivní chybu', function (string $jobId) {
    $scene = Appointments::scene();

    $outcome = readTurn($scene->company, readRoom($scene->company, $scene->customerId), JobStatusTool::NAME, ['job_id' => $jobId]);

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toBe(JobStatusTool::NOT_FOUND);
})->with(['neexistující' => '0195d3a0-0000-7000-8000-000000000000', 'není UUID' => 'koupelna']);

it('job_status v místnosti bez člověka: neznámá zakázka dá prázdný výsledek, zakázku zákazníka odmítne brána', function (bool $known) {
    $a = Firmy::vytvor('Hájek instalatérství');
    $customer = (string) Rooms::sms($a, '+420777123456', 'Dobrý den.')->senderPersonId;
    $job = Jobs::create($a, $customer);
    $room = (string) Rooms::sms($a, null, 'Jak to vypadá s mou zakázkou?')->roomId;

    $outcome = readTurn($a, $room, JobStatusTool::NAME, ['job_id' => $known ? $job : '0195d3a0-0000-7000-8000-000000000000']);

    if ($known) {
        expect($outcome->isError)->toBeTrue()
            ->and($outcome->text)->toContain(CustomerScopeStep::OTHER_CUSTOMER);
    } else {
        expect(readBody($outcome))->toBeNull();
    }
})->with(['zakázka zákazníka' => true, 'neznámá zakázka' => false]);

it('čtení zakázky za zákazníka neprozradí cizí zakázku ani při chybě brány', function () {
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();

    $read = fn (string $jobId) => CompanyContext::run($scene->company->id, fn () => app(JobLookup::class)->ofPerson($scene->customerId, $jobId)?->id);

    expect($read($scene->jobId))->toBe($scene->jobId)
        ->and($read($other->jobId))->toBeNull();
});
