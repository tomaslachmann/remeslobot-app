<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\UpdateJobContact\Operations\Add\AddContactOperation;
use App\Domain\Assistant\Tools\UpdateJobContact\UpdateJobContactTool;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobContact;
use App\Domain\Jobs\JobStatus;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Kontaktní osoba zakázky z věty řemeslníka `update_job_contact` operací `add` (#1567, story #1562 UC-8): přidání přes
 * `AddJobContact`, zakázka z `job_id`, jinak jediná otevřená zakázka zákazníka (`JobOrCustomer::openJob`). Tabulka chování
 * z ticketu je tu řádek po řádku; odebrání (#1922) tu není. Model je falešný.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    Queue::fake();
    $this->scene = Appointments::scene();
    $this->jana = People::create($this->scene->company, 'Jana Nováková', '603111222', []);
    BlindFake::knows($this->scene->jobId, 'zakázka scény z přípravy testu; Bára ji má z hledání, test ten krok vynechává');
    BlindFake::knows($this->scene->customerId, 'zákazník scény z přípravy testu; Bára ho má z hledání, test ten krok vynechává');
    BlindFake::knows($this->jana, 'člověk z přípravy testu; Bára ho má z record_person, test ten krok vynechává');

    /** Jeden tah řemeslníka s voláním nástroje; vrátí [text, chyba] výsledku. */
    $this->call = function (array $input, string $said = 'Za Nováka u koupelny píše jeho žena Jana.'): array {
        $call = Reply::withToolCall(UpdateJobContactTool::NAME, ['operation' => AddContactOperation::NAME, 'job_id' => null, 'name' => null, 'person_id' => null, UpdateJobContactTool::CONTACT => $this->jana, ...$input], id: 'call_'.Str::random(6));

        return ReplyTurns::results(TradesmanTurns::ask($this->scene, $said, [$call, Reply::withText('Hotovo.')]))[0];
    };
    /** Kontaktní osoby zakázek firmy jako [zakázka, člověk]. */
    $this->contacts = fn (): array => CompanyContext::run($this->scene->company->id, fn () => JobContact::query()->orderBy('created_at')->get()
        ->map(fn (JobContact $contact) => [$contact->job_id, $contact->person_id])->all());
});

afterEach(fn () => Turns::repairInserts());

it('„za Nováka u koupelny píše jeho žena Jana“: Jana je kontaktní osobou zakázky, zákazníkovi nic neodešlo', function () {
    [$text, $error] = ($this->call)(['job_id' => $this->scene->jobId]);

    expect($error)->toBeFalse()
        ->and($text)->toStartWith('Hotovo: Jana Nováková')->toContain("job_id {$this->scene->jobId}")->toEndWith('Zákazníkovi nic neodešlo.')
        ->and(($this->contacts)())->toBe([[$this->scene->jobId, $this->jana]])
        ->and(Jobs::events($this->scene->company, 'job.contact'))->toHaveCount(1)
        ->and(TradesmanTurns::outbound($this->scene->company))->toBe(0);
});

it('zakázka podle zákazníka: jeho jediná otevřená zakázka', function () {
    [$text, $error] = ($this->call)(['person_id' => $this->scene->customerId]);

    expect($text)->toContain("job_id {$this->scene->jobId}")
        ->and($error)->toBeFalse()
        ->and(($this->contacts)())->toBe([[$this->scene->jobId, $this->jana]]);
});

it('Novák má dvě otevřené zakázky: nic se nezapíše, Bára dostane výpis a zeptá se kterou', function () {
    Jobs::create($this->scene->company, $this->scene->customerId, 'Plot');

    [$text, $error] = ($this->call)(['person_id' => $this->scene->customerId]);

    expect($error)->toBeFalse()
        ->and($text)->toContain('Koupelna Nováková')->toContain('Plot')->toEndWith(UpdateJobContactTool::WHICH)
        ->and(($this->contacts)())->toBe([]);
});

it('zákazník bez otevřené zakázky: nic se nezapíše, Bára se zeptá, ke které zakázce', function () {
    Jobs::run($this->scene->company, new AdvanceJobStatus($this->scene->jobId, JobStatus::Lost, CloseReason::Other));

    [$text, $error] = ($this->call)(['person_id' => $this->scene->customerId]);

    // Zákazník scény je jen číslo ze SMS: místo jména ho výsledek pojmenuje kontaktem.
    expect([$text, $error])->toBe([sprintf(UpdateJobContactTool::NO_OPEN_JOB, '+420 777 123 456'), true])
        ->and(($this->contacts)())->toBe([]);
});

it('Jana je zákazník té zakázky: odmítnuto s důvodem, nic se nezapíše', function () {
    [$text, $error] = ($this->call)(['job_id' => $this->scene->jobId, UpdateJobContactTool::CONTACT => $this->scene->customerId]);

    expect($error)->toBeTrue()
        ->and($text)->toBe(sprintf(AddContactOperation::REJECTED, 'Zákazník nemůže být kontaktní osobou vlastní zakázky.'))
        ->and(($this->contacts)())->toBe([]);
});

it('Jana už kontaktní osobou je: nic se nezmění a Bára to ví', function () {
    ($this->call)(['job_id' => $this->scene->jobId]);

    [$text, $error] = ($this->call)(['job_id' => $this->scene->jobId], 'Jana za něj píše, jak jsem říkal.');

    expect($error)->toBeFalse()
        ->and($text)->toStartWith('Jana Nováková')->toContain('už kontaktní osobou zakázky')
        ->and(($this->contacts)())->toHaveCount(1);
});

it('bez kontaktní osoby, s neznámým člověkem nebo neznámou zakázkou: nic se nezapíše a Bára dostane radu', function (array $input, string $expected) {
    foreach (array_filter($input) as $id) {
        BlindFake::knows($id, 'vymyšlené ID; test ověřuje, že ho kód odmítne');
    }
    [$text, $error] = ($this->call)([...$input, 'job_id' => $input['job_id'] ?? $this->scene->jobId]);

    expect([$text, $error])->toBe([$expected, true])
        ->and(($this->contacts)())->toBe([]);
})->with([
    'bez contact_person_id' => [[UpdateJobContactTool::CONTACT => null], AddContactOperation::NO_CONTACT],
    'neexistující člověk' => [[UpdateJobContactTool::CONTACT => '0198f1a0-0000-7000-8000-000000000000'], AddContactOperation::NO_CONTACT],
    'neznámá zakázka' => [['job_id' => '0198f1a0-0000-7000-8000-000000000001'], UpdateJobContactTool::NO_JOB],
]);

it('bez zakázky i zákazníka: nic se nezapíše', function () {
    [$text, $error] = ($this->call)([]);

    expect([$text, $error])->toBe([UpdateJobContactTool::NO_JOB, true])
        ->and(($this->contacts)())->toBe([]);
});
