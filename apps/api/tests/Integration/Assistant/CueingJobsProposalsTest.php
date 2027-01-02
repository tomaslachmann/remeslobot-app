<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\Actions\RemoveJobContact;
use App\Domain\Jobs\JobStatus;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\TurnOrigins;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Tabulka testů #522 přes konzumenta podnětů (šev 1): změny zakázky, vyřízené návrhy a technické
 * přechody. Konzument vidí jen commitnuté události, proto čistá databáze. Předání po tahu `customer`
 * je v AssistantCuesTest, přímé testy typů v CueingEventsTest.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    // Pevný den: podnět v noci čeká na ráno a potvrzené zrušení posouvá hodiny o 25 hodin.
    $this->travelTo(CarbonImmutable::parse('2026-11-09 10:00', 'Europe/Prague'));
    Proposals::registerTestModules();
    Queue::fake([RunAssistantTurn::class]);
});

/** Konzumenti dvakrát: událost, kterou zapíše konzument (vyřízení návrhu), vidí podněty až v dalším běhu. */
function cueingConsumers(): void
{
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();
}

/** @return list<AssistantCue> */
function cueingCues(Company $company): array
{
    return CompanyContext::run($company->id, fn () => array_values(AssistantCue::query()->orderBy('created_at')->get()->all()));
}

/** Podnět z poslední události typu `$type`. */
function cueingCueOf(Company $company, string $type): ?AssistantCue
{
    return CompanyContext::run($company->id, function () use ($type) {
        $event = app(EventLog::class)->find((int) DB::table('domain_events')->where('type', $type)->max('seq'));

        return AssistantCue::query()->where('source_ref', $event->id)->first();
    });
}

/** @return list<array{string, string}> subjekty jobů myslícího tahu */
function cueingTurns(Company $company): array
{
    return Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->mode === AssistantMode::Watcher && $job->companyId === $company->id)
        ->map(fn (RunAssistantTurn $job) => [$job->subjectType, $job->subjectId])->values()->all();
}

it('změna zakázky: podnět event k zakázce, job watcher nad subjektem job doběhne bez pádu', function (string $type, Closure $before, Closure $happens) {
    RecordingOutbound::reset();
    $a = Companies::create('Hájek podlahy');
    $customer = People::create($a, 'Jan Novák', '777123456');
    $job = $before($a, $customer);
    cueingConsumers();

    $job = $happens($a, $customer, $job);
    cueingConsumers();

    expect(cueingCueOf($a, $type)?->only(['subject_type', 'subject_id', 'kind']))->toBe(['subject_type' => 'job', 'subject_id' => $job, 'kind' => CueKind::Event])
        ->and(cueingTurns($a))->toContain(['job', $job]);

    FakeModel::swap([ReplyTurns::silent()]);
    (new RunAssistantTurn($a->id, 'job', $job, AssistantMode::Watcher))->handle(app(AssistantTurns::class));

    expect(CompanyContext::run($a->id, fn () => DB::table('assistant_turns')->where('mode', 'watcher')->pluck('state')->all()))->toBe(['done'])
        ->and(RecordingOutbound::$sent)->toBe([]);
})->with([
    'job.created' => ['job.created', fn () => null, fn (Company $a, string $customer) => Jobs::create($a, $customer)],
    'job.status_changed' => ['job.status_changed', fn (Company $a, string $customer) => Jobs::create($a, $customer), function (Company $a, string $customer, string $job) {
        // Otevřený stav: zavřenou zakázku bez otevřených dokladů stráž zahodí (closed_subject).
        CompanyActions::run($a, new OverrideJobStatus($job, JobStatus::Agreed, 1));

        return $job;
    }],
    'job.contact_added' => ['job.contact_added', fn (Company $a, string $customer) => Jobs::create($a, $customer), function (Company $a, string $customer, string $job) {
        Jobs::run($a, new AddJobContact($job, People::create($a, 'Eva Nováková', '777123457')));

        return $job;
    }],
]);

it('job.contact_removed: podnět nevzniká (technický přechod)', function () {
    $a = Companies::create('Hájek podlahy');
    $job = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));
    $contact = People::create($a, 'Eva Nováková', '777123457');
    Jobs::run($a, new AddJobContact($job, $contact));
    cueingConsumers();

    Jobs::run($a, new RemoveJobContact($job, $contact));
    cueingConsumers();

    expect(array_column(Jobs::events($a, 'job.contact_removed'), 'aggregate_id'))->toBe([$job])
        ->and(cueingCues($a))->toBe([])
        ->and(cueingTurns($a))->toBe([]);
});

it('návrh v místnosti, který nevyšel: podnět event k místnosti', function (string $outcome, Closure $settle) {
    $a = Companies::create('Hájek podlahy');
    $room = Proposals::room($a);
    cueingConsumers();

    $settle($a, $room);
    cueingConsumers();

    expect(array_column(array_column(CompanyActions::events($a, 'proposal.settled'), 'payload'), 'outcome'))->toBe([$outcome])
        ->and(cueingCueOf($a, 'proposal.settled')?->only(['subject_type', 'subject_id', 'kind']))->toBe(['subject_type' => 'room', 'subject_id' => $room, 'kind' => CueKind::Event])
        ->and(cueingTurns($a))->toBe([['room', $room]]);
})->with([
    'declined' => ['declined', fn (Company $a, string $room) => Proposals::answer($a, Proposals::tradesman($a), Proposals::approval($a, $room), ['decision' => 'decline'])],
    'withdrawn (řemeslník potvrdil zrušení)' => ['withdrawn', fn (Company $a, string $room) => Proposals::cancelledByTradesman($a, $room)],
    'failed' => ['failed', fn (Company $a, string $room) => Proposals::answer($a, Proposals::tradesman($a), Proposals::approval($a, $room, ['type' => 'test_command', 'input' => ['fail' => true]]), ['decision' => 'approve'])],
]);

it('karta, jejíž výsledek spustí tah v rozhovoru řemeslníka, podnět nezaloží: jedna karta, jedna reakce (review #1177 S1)', function (AssistantMode $mode, string $subject, array $input, string $decision) {
    $a = Companies::create('Hájek podlahy');
    $room = Proposals::room($a);
    $user = Proposals::tradesman($a);
    $turn = Turns::finished($a, $mode, $subject === 'conversation' ? $user : $room, $subject);
    $card = Proposals::id(Proposals::send($a, Proposals::make('approval', ['text' => 'Poslat Novákovi odpověď?', 'command' => ['type' => 'test_command', 'input' => $input]], $room, turnId: $turn)));
    cueingConsumers();

    Proposals::answer($a, $user, $card, ['decision' => $decision]);
    cueingConsumers();

    expect(CompanyActions::events($a, 'proposal.settled'))->toHaveCount(1)
        ->and(cueingCues($a))->toBe([])
        ->and(cueingTurns($a))->toBe([])
        ->and(Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectType === 'conversation' && $job->subjectId === $user))->toHaveCount(1);
})->with([
    'zamítnutá karta z rozhovoru (#761)' => [AssistantMode::Tradesman, 'conversation', [], 'decline'],
    'neprovedená karta z myšlení jde tomu, kdo ji schválil (#823)' => [AssistantMode::Watcher, 'room', ['fail' => true], 'approve'],
]);

it('zamítnutá karta bez místa v rozhovoru (z tahu zákazníka nebo z myšlení): výsledek jen zapsaný, tah nevznikne, podnět ano (review #1177 L3-1)', function (AssistantMode $mode) {
    $a = Companies::create('Hájek podlahy');
    $room = Proposals::room($a);
    $user = Proposals::tradesman($a);
    $card = Proposals::id(Proposals::send($a, Proposals::make('approval', ['text' => 'Poslat Novákovi odpověď?', 'command' => ['type' => 'test_command', 'input' => []]], $room, turnId: Turns::finished($a, $mode, $room))));
    cueingConsumers();

    Proposals::answer($a, $user, $card, ['decision' => 'decline']);
    cueingConsumers();

    expect(cueingCueOf($a, 'proposal.settled')?->only(['subject_type', 'subject_id']))->toBe(['subject_type' => 'room', 'subject_id' => $room])
        ->and(cueingTurns($a))->toBe([['room', $room]])
        ->and(Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectType === 'conversation'))->toHaveCount(0);
})->with(['tah zákazníka' => AssistantMode::Customer, 'myšlení' => AssistantMode::Watcher]);

it('karta z rozhovoru, kterou zamítl kolega: tah v rozhovoru nevznikne, takže podnět ano (#777, review #1177 L2-2)', function () {
    $a = Companies::create('Hájek podlahy');
    $room = Proposals::room($a);
    $owner = Proposals::tradesman($a);
    $colleague = Proposals::tradesman($a);
    $card = Proposals::id(Proposals::send($a, Proposals::make('approval', ['text' => 'Poslat Novákovi odpověď?', 'command' => ['type' => 'test_command', 'input' => []]], $room, turnId: Turns::finished($a, AssistantMode::Tradesman, $owner, 'conversation'))));
    cueingConsumers();

    Proposals::answer($a, $colleague, $card, ['decision' => 'decline']);
    cueingConsumers();

    expect(cueingCueOf($a, 'proposal.settled')?->only(['subject_type', 'subject_id']))->toBe(['subject_type' => 'room', 'subject_id' => $room])
        ->and(cueingTurns($a))->toBe([['room', $room]])
        ->and(Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectType === 'conversation'))->toHaveCount(0);
});

it('návrh nad zakázkou, který nevyšel: podnět a myšlení nad zakázkou; nad zakázkou, která mezitím zmizela, nic (#1158)', function (bool $vanished) {
    $a = Companies::create('Hájek podlahy');
    $job = Jobs::create($a, People::create($a, 'Petr Svoboda', '+420602333444'), 'Koupelna Svoboda');
    $card = Proposals::id(Proposals::send($a, Proposals::make('approval', ['text' => 'Připomenout fakturu?', 'command' => ['type' => 'test_command', 'input' => []]], $job, subjectType: 'job')));
    cueingConsumers();
    if ($vanished) {
        DB::connection(Connections::OWNER)->transaction(function ($owner) use ($job) {
            $owner->statement('set local session_replication_role = replica');
            $owner->table('jobs')->where('id', $job)->delete();
        });
    }

    Proposals::answer($a, Proposals::tradesman($a), $card, ['decision' => 'decline']);
    cueingConsumers();

    expect(CompanyActions::events($a, 'proposal.settled'))->toHaveCount(1)
        ->and(cueingCueOf($a, 'proposal.settled')?->only(['subject_type', 'subject_id', 'kind']))->toBe($vanished ? null : ['subject_type' => 'job', 'subject_id' => $job, 'kind' => CueKind::Event])
        ->and(cueingTurns($a))->toBe($vanished ? [] : [['job', $job]]);
})->with(['zakázka je' => false, 'zakázka zmizela' => true]);

it('potvrzené oznámení nad zakázkou podnět nezaloží (rozhodnutí orchestrátora 17. 11. 2026, #1158)', function () {
    $a = Companies::create('Hájek podlahy');
    $job = Jobs::create($a, People::create($a, 'Petr Svoboda', '+420602333444'), 'Koupelna Svoboda');
    $card = Proposals::id(Proposals::send($a, Proposals::make('notice', ['text' => 'Koupelna je hotová, ale není vyfakturovaná.'], $job, subjectType: 'job')));
    cueingConsumers();

    Proposals::answer($a, Proposals::tradesman($a), $card, ['acknowledged' => true]);
    cueingConsumers();

    expect(array_column(array_column(CompanyActions::events($a, 'proposal.settled'), 'payload'), 'outcome'))->toBe(['answered'])
        ->and(cueingCues($a))->toBe([])
        ->and(cueingTurns($a))->toBe([]);
});

it('návrh v místnosti s ostatními výsledky: podnět nevzniká', function (string $outcome, Closure $settle) {
    $a = Companies::create('Hájek podlahy');
    $room = Proposals::room($a);
    cueingConsumers();

    $settle($a, $room);
    cueingConsumers();

    expect(array_column(array_column(CompanyActions::events($a, 'proposal.settled'), 'payload'), 'outcome'))->toBe([$outcome])
        ->and(cueingCues($a))->toBe([])
        ->and(cueingTurns($a))->toBe([]);
})->with([
    'approved' => ['approved', fn (Company $a, string $room) => Proposals::answer($a, Proposals::tradesman($a), Proposals::approval($a, $room), ['decision' => 'approve'])],
    'answered' => ['answered', fn (Company $a, string $room) => Proposals::answer($a, Proposals::tradesman($a), Proposals::question($a, $room), ['text' => 'V pátek po obědě.'])],
    // Stažení parťákem (zakladatel 8. 11. 2026 v PR #675): vlastní výměna otázky parťáka nebudí.
    'withdrawn (parťák nahradil otázku)' => ['withdrawn', fn (Company $a, string $room) => Proposals::supersededByAssistant($a, $room)],
    'withdrawn (parťák stáhl otázku)' => ['withdrawn', fn (Company $a, string $room) => app(DomainProposals::class)->withdraw(Actor::assistant($a->id), Proposals::question($a, $room), 'withdraw-1')],
]);

it('předání pod klíčem skutečného tahu budí jen po tahu customer', function (AssistantMode $mode, Closure $key, bool $cues) {
    $a = Companies::create('Hájek podlahy');
    $room = Proposals::room($a);
    $turn = Turns::finished($a, $mode, $room);
    cueingConsumers();

    Proposals::send($a, new RaiseProposal(
        type: 'question',
        subjectType: 'room',
        subjectId: $room,
        payload: [
            'kind' => 'handoff', 'reason' => 'tool_limit', 'after_input_id' => null, 'last_input_id' => (string) Str::uuid7(),
            'pending_tools' => [], 'customer_notified' => false,
        ],
        idempotencyKey: $key($turn),
        turnId: $turn,
        agentVersion: 'test-1',
        about: About::card(),
    ));
    cueingConsumers();

    expect(cueingCueOf($a, 'proposal.raised')?->only(['subject_type', 'subject_id', 'kind']))->toBe($cues ? ['subject_type' => 'room', 'subject_id' => $room, 'kind' => CueKind::Event] : null)
        // Předání z tahu zákazníka je vlastní krok Báry: podnět vznikne, ale Hlídač ho odloží (CustomerStepGuard, #1200).
        ->and(cueingTurns($a))->toBe([])
        ->and(cueingCueOf($a, 'proposal.raised')?->batched_at !== null)->toBe($cues);
})->with([
    'customer, předání' => [AssistantMode::Customer, TurnKey::handoff(...), true],
    'customer, poslední pojistka' => [AssistantMode::Customer, TurnKey::lastResort(...), true],
    'watcher' => [AssistantMode::Watcher, TurnKey::handoff(...), false],
    'tradesman' => [AssistantMode::Tradesman, TurnKey::handoff(...), false],
]);

it('režim tahu čte skutečný adaptér: customer jen tah customer, neznámý tah ani ne-UUID ne', function () {
    $a = Companies::create('Hájek podlahy');
    $turns = array_map(fn (AssistantMode $mode) => Turns::finished($a, $mode), [AssistantMode::Customer, AssistantMode::Watcher, AssistantMode::Tradesman]);
    $fromCustomer = fn (string $turnId) => CompanyContext::run($a->id, fn () => app(TurnOrigins::class)->fromCustomer($turnId));

    expect(array_map($fromCustomer, [...$turns, (string) Str::uuid7(), 'turn-1']))->toBe([true, false, false, false, false]);
});
