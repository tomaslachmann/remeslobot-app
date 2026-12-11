<?php

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\UpdateJobContact\Operations\Remove\RemoveJobContactOperation;
use App\Domain\Assistant\Tools\UpdateJobContact\UpdateJobContactTool;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\Actions\RemoveJobContact;
use App\Domain\Jobs\JobContact;
use App\Domain\Jobs\JobStatus;
use App\Domain\Proposals\Commands\RemoveJobContact\RemoveJobContactCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Steps\AssistantStep;
use App\Domain\Steps\StepKind;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardInResults;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Odebrání kontaktní osoby zakázky větou `update_job_contact` operací `remove` (#1922, díl B z #1567, story #1562 UC-8):
 * „Jana už za něj nepíše“ je vždy karta s příkazem `remove_job_contact` (akce je `confirm_until_granted` a bez oblasti);
 * kontaktní osoba se odebere až po souhlasu, krok je v deníku a zákazníkovi nic neodejde. Model je falešný.
 */

uses(CleanDatabase::class);

/** Kód odmítnutí, které `$run` vyhodí; `null`, když projde. */
function rejectionCode(Closure $run): ?string
{
    try {
        $run();
    } catch (Rejection $rejection) {
        return $rejection->reasonCode;
    }

    return null;
}

beforeEach(function () {
    TradesmanTurns::install();
    Queue::fake();
    $this->scene = Appointments::scene();
    $this->jana = People::create($this->scene->company, 'Jana Nováková', '603111222', []);
    BlindFake::knows($this->scene->jobId, 'zakázka scény z přípravy testu; Bára ji má z hledání, test ten krok vynechává');
    BlindFake::knows($this->scene->customerId, 'zákazník scény z přípravy testu; Bára ho má z hledání, test ten krok vynechává');
    BlindFake::knows($this->jana, 'člověk z přípravy testu; Bára ho má ze záznamu zakázky, test ten krok vynechává');

    /** Jana je kontaktní osobou zakázky scény. */
    $this->link = fn () => Jobs::run($this->scene->company, new AddJobContact($this->scene->jobId, $this->jana));
    /** Jeden tah řemeslníka s voláním `remove`; vrátí [text, chyba] výsledku. */
    $this->remove = function (array $input = [], string $said = 'Jana už za něj nepíše.'): array {
        $call = Reply::withToolCall(UpdateJobContactTool::NAME, ['operation' => RemoveJobContactOperation::NAME, 'job_id' => $this->scene->jobId, 'name' => null, 'person_id' => null, UpdateJobContactTool::CONTACT => $this->jana, ...$input], id: 'call_'.Str::random(6));

        return ReplyTurns::results(TradesmanTurns::ask($this->scene, $said, [$call, Reply::withText('Rozumím.')]))[0];
    };
    $this->contacts = fn (): array => CompanyContext::run($this->scene->company->id, fn () => JobContact::query()->orderBy('created_at')->get()
        ->map(fn (JobContact $contact) => [$contact->job_id, $contact->person_id])->all());
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [RemoveJobContactCommand::NAME])->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'status' => $card->status, 'payload' => json_decode($card->payload, true)])->all());
});

afterEach(fn () => Turns::repairInserts());

it('„Jana už za něj nepíše“: z volání je karta, bez souhlasu zůstává Jana kontaktní osobou a zákazníkovi nic neodešlo', function () {
    ($this->link)();

    [$text, $error] = ($this->remove)();

    $cards = ($this->cards)();
    expect($error)->toBeFalse()
        ->and($cards)->toHaveCount(1)
        ->and($cards[0]['payload']['command']['input'])->toBe(['job_id' => $this->scene->jobId, 'person_id' => $this->jana])
        ->and($cards[0]['payload']['text'])->toBe('Odebrat kontaktní osobu Jana Nováková, +420 603 111 222 od zakázky „Koupelna Nováková“ (zákazník +420 777 123 456)?')
        ->and($text)->toBe(CardInResults::said($cards[0]['payload']['text']))
        ->and(($this->contacts)())->toBe([[$this->scene->jobId, $this->jana]])
        ->and(TradesmanTurns::outbound($this->scene->company))->toBe(0);
});

it('po schválení karty je kontaktní osoba odebraná, krok je v deníku a zákazníkovi nic neodešlo', function () {
    ($this->link)();
    ($this->remove)();

    Proposals::answer($this->scene->company, $this->scene->workerId, ($this->cards)()[0]['id'], ['decision' => 'approve']);
    Turns::drainEvents();

    expect(($this->contacts)())->toBe([])
        ->and(Jobs::events($this->scene->company, 'job.contact_removed'))->toHaveCount(1)
        ->and(CompanyContext::run($this->scene->company->id, fn () => AssistantStep::query()->where('kind', StepKind::Did)->where('deferred_command', RemoveJobContactCommand::NAME)->count()))->toBe(1)
        ->and(TradesmanTurns::outbound($this->scene->company))->toBe(0);
});

it('karta je i s povolenou oblastí: odebrání je bez oblasti, vždy ho schvaluje řemeslník', function () {
    GrantedAreas::install(true);
    ($this->link)();

    ($this->remove)();

    expect(($this->cards)())->toHaveCount(1)
        ->and(($this->contacts)())->toHaveCount(1);
});

it('dvojí volání v tahu: na řemeslníka čeká jedna karta', function () {
    ($this->link)();
    ($this->remove)();
    ($this->remove)([], 'Jana opravdu nepíše.');

    expect(($this->cards)())->toHaveCount(1);
});

it('Jana kontaktní osobou zakázky není: karta nevznikne a Bára to ví', function () {
    [$text, $error] = ($this->remove)();

    expect($error)->toBeFalse()
        ->and($text)->toStartWith('Nic se nezměnilo: Jana Nováková')->toContain('kontaktní osobou zakázky „Koupelna Nováková“ není')
        ->and(($this->cards)())->toBe([]);
});

it('bez contact_person_id nebo s neznámým člověkem: karta nevznikne a Bára dostane radu', function (?string $id) {
    ($this->link)();
    BlindFake::knows($id ?? $this->jana, 'vymyšlené ID; test ověřuje, že ho kód odmítne');

    [$text, $error] = ($this->remove)([UpdateJobContactTool::CONTACT => $id]);

    expect([$text, $error])->toBe([RemoveJobContactOperation::NO_CONTACT, true])
        ->and(($this->cards)())->toBe([]);
})->with([null, '0198f1a0-0000-7000-8000-000000000000']);

it('zakázka podle zákazníka: karta se založí k jeho jediné otevřené zakázce', function () {
    ($this->link)();

    ($this->remove)(['job_id' => null, 'person_id' => $this->scene->customerId]);

    expect(array_column(array_column(array_column(($this->cards)(), 'payload'), 'command'), 'input'))->toBe([['job_id' => $this->scene->jobId, 'person_id' => $this->jana]]);
});

it('příkaz: neplatný vstup, cizí firma a člověk, který kontaktní osobou není, při vzniku odmítne', function (array $input, string $code) {
    $command = app(RemoveJobContactCommand::class);
    $subject = new SubjectRef('job', $this->scene->jobId);
    $foreign = People::create(Companies::create('Jiná firma'), 'Eva Cizí', '604555666', []);

    $input = array_map(fn (mixed $value) => $value === '{foreign}' ? $foreign : $value, $input);

    expect(rejectionCode(fn () => CompanyContext::run($this->scene->company->id, fn () => $command->validate($input, $subject))))->toBe($code);
})->with([
    'nic dalšího' => [['job_id' => '0198f1a0-0000-7000-8000-000000000003', 'person_id' => '0198f1a0-0000-7000-8000-000000000004', 'note' => 'x'], 'invalid_payload'],
    'chybí člověk' => [['job_id' => '0198f1a0-0000-7000-8000-000000000001'], 'invalid_payload'],
    'neznámá zakázka' => [['job_id' => '0198f1a0-0000-7000-8000-000000000001', 'person_id' => '0198f1a0-0000-7000-8000-000000000002'], 'invalid_payload'],
    'člověk jiné firmy' => [['job_id' => '0198f1a0-0000-7000-8000-000000000001', 'person_id' => '{foreign}'], 'invalid_payload'],
]);

it('příkaz: člověk, který u zakázky kontaktní osobou není, karta bez účinku se nezaloží', function () {
    $command = app(RemoveJobContactCommand::class);

    $validate = fn () => CompanyContext::run($this->scene->company->id, fn () => $command->validate(['job_id' => $this->scene->jobId, 'person_id' => $this->jana], new SubjectRef('job', $this->scene->jobId)));

    expect(rejectionCode($validate))->toBe('unchanged');
    ($this->link)();
    expect(rejectionCode($validate))->toBeNull();
});

it('Jana mezi kartou a souhlasem zmizela jinak: schválení nic nezmění a nic neodejde', function () {
    ($this->link)();
    ($this->remove)();
    Jobs::run($this->scene->company, new RemoveJobContact($this->scene->jobId, $this->jana));

    Proposals::answer($this->scene->company, $this->scene->workerId, ($this->cards)()[0]['id'], ['decision' => 'approve']);
    Turns::drainEvents();

    expect(($this->contacts)())->toBe([])
        ->and(Jobs::events($this->scene->company, 'job.contact_removed'))->toHaveCount(1)
        ->and(TradesmanTurns::outbound($this->scene->company))->toBe(0);
});

it('Jana se mezi kartou a souhlasem sloučí s jinou: schválení nic neodebere a kontaktní osoba zůstane výslednému člověku', function () {
    ($this->link)();
    ($this->remove)();
    $kept = People::create($this->scene->company, 'Jana Nováková', '603999888', []);
    People::merge($this->scene->company, $this->jana, $kept);
    $removedBefore = count(Jobs::events($this->scene->company, 'job.contact_removed'));

    Proposals::answer($this->scene->company, $this->scene->workerId, ($this->cards)()[0]['id'], ['decision' => 'approve']);
    Turns::drainEvents();

    expect(($this->contacts)())->toBe([[$this->scene->jobId, $kept]])
        ->and(Jobs::events($this->scene->company, 'job.contact_removed'))->toHaveCount($removedBefore);
});

it('uzavřená zakázka: kontaktní osoba jde odebrat, jen není kam psát dál', function () {
    ($this->link)();
    Jobs::run($this->scene->company, new OverrideJobStatus($this->scene->jobId, JobStatus::Lost, Jobs::load($this->scene->company, $this->scene->jobId)->version));

    ($this->remove)();
    Proposals::answer($this->scene->company, $this->scene->workerId, ($this->cards)()[0]['id'], ['decision' => 'approve']);
    Turns::drainEvents();

    expect(($this->contacts)())->toBe([]);
});

it('job_id zakázky jiné firmy: karta nevznikne a Bára dostane radu', function () {
    $foreignScene = Appointments::scene(Companies::create('Jiná firma'));
    BlindFake::knows($foreignScene->jobId, 'ID zakázky cizí firmy; test ověřuje, že ho kód nepřijme');
    ($this->link)();

    [$text, $error] = ($this->remove)(['job_id' => $foreignScene->jobId]);

    expect([$text, $error])->toBe([UpdateJobContactTool::NO_JOB, true])
        ->and(($this->cards)())->toBe([])
        ->and(($this->contacts)())->toBe([[$this->scene->jobId, $this->jana]]);
});
