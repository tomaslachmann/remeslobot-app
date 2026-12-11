<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\RecordPerson\Operations\Record\RecordOperation;
use App\Domain\Assistant\Tools\RecordPerson\RecordPersonTool;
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
use Tests\Support\Companies;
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

it('Jana je sloučená do jiného člověka: kontaktní osobou se stane výsledný člověk', function () {
    $into = People::create($this->scene->company, 'Jana Nováková', '603999888', []);
    People::merge($this->scene->company, $this->jana, $into);
    BlindFake::knows($into, 'člověk z přípravy testu; sloučení stará ID převádí na výsledné');

    [$text, $error] = ($this->call)(['job_id' => $this->scene->jobId]);

    expect($error)->toBeFalse()
        ->and($text)->toContain("person_id {$into}")
        ->and(($this->contacts)())->toBe([[$this->scene->jobId, $into]]);
});

it('člověk z jiné firmy v contact_person_id: nikdo takový, nic se nezapíše', function () {
    $foreign = People::create(Companies::create('Jiná firma'), 'Eva Cizí', '604555666', []);
    BlindFake::knows($foreign, 'ID člověka cizí firmy; test ověřuje, že ho kód nepřijme');

    [$text, $error] = ($this->call)(['job_id' => $this->scene->jobId, UpdateJobContactTool::CONTACT => $foreign]);

    expect([$text, $error])->toBe([AddContactOperation::NO_CONTACT, true])
        ->and(($this->contacts)())->toBe([]);
});

it('zákazník zadaný jménem, které sedí na víc lidí: nic se nezapíše, Bára se zeptá, koho řemeslník myslí', function () {
    People::create($this->scene->company, 'Petr Novák', '605111111');
    People::create($this->scene->company, 'Marie Nováková', '605222222');

    [$text, $error] = ($this->call)(['name' => 'Novák']);

    expect($text)->toEndWith(UpdateJobContactTool::AFTER_CANDIDATES)
        ->and($error)->toBeFalse()
        ->and(($this->contacts)())->toBe([]);
});

it('zákazník zadaný celým jménem: jeho jediná otevřená zakázka', function () {
    $novak = People::create($this->scene->company, 'Petr Novák', '605111111');
    $job = Jobs::create($this->scene->company, $novak, 'Plot');

    [$text, $error] = ($this->call)(['name' => 'Petr Novák']);

    expect($error)->toBeFalse()
        ->and($text)->toContain("job_id {$job}")
        ->and(($this->contacts)())->toBe([[$job, $this->jana]]);
});

it('uzavřená zakázka s výslovným job_id: kontaktní osoba se přidá', function () {
    Jobs::run($this->scene->company, new AdvanceJobStatus($this->scene->jobId, JobStatus::Lost, CloseReason::Other));

    [$text, $error] = ($this->call)(['job_id' => $this->scene->jobId]);

    expect($error)->toBeFalse()
        ->and($text)->toStartWith('Hotovo: Jana Nováková')
        ->and(($this->contacts)())->toBe([[$this->scene->jobId, $this->jana]]);
});

it('celý řádek tabulky v jednom tahu: record_person zapíše Janu a update_job_contact dostane její ID z výsledku', function () {
    $record = Reply::withToolCall(RecordPersonTool::NAME, ['operation' => RecordOperation::NAME, 'name' => 'Eva Nováková', 'phone' => '606 777 888', 'short_name' => 'Eva', 'initial' => 'E', 'genitive' => 'Evy', 'dative' => 'Evě', 'accusative' => 'Evu', 'instrumental' => 'Evou'], id: 'call_person');
    $contact = fn (Prompt $prompt): Reply => Reply::withToolCall(UpdateJobContactTool::NAME, [
        'operation' => AddContactOperation::NAME, 'job_id' => $this->scene->jobId, 'name' => null, 'person_id' => null,
        UpdateJobContactTool::CONTACT => preg_match('~person_id ([0-9a-f-]{36})~', ReplyTurns::lastResult($prompt), $found) === 1 ? $found[1] : '',
    ], id: 'call_contact');

    $results = ReplyTurns::results(TradesmanTurns::ask($this->scene, 'Za Nováka u koupelny píše jeho žena Eva, 606 777 888.', [$record, $contact, Reply::withText('Hotovo.')]));

    expect($results[0][1])->toBeFalse()
        ->and($results[1][1])->toBeFalse()
        ->and($results[1][0])->toStartWith('Hotovo: Eva Nováková')
        ->and(array_column(($this->contacts)(), 0))->toBe([$this->scene->jobId]);
});
