<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\PersonErasure\EraseTurnLog;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Conversation\Actions\AppendEntry;
use App\Domain\Conversation\Actions\KeepChangeSentence;
use App\Domain\Conversation\Actions\KeepConversationSummary;
use App\Domain\Conversation\Actions\ReserveChangeSentence;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\EditPaper;
use App\Domain\People\Actions\EraseLateWrites;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\ErasureLedger\ErasureLedger;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use App\Support\Time\DatabaseClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversation\ChangeSentences;
use Tests\Support\Conversation\ConversationSummaries;
use Tests\Support\Jobs;

/*
 * Co po výmazu člověka zbývalo z práce Báry (#1569): odpověď tahu, který při výmazu běžel, text kroků v deníku a tahy nad
 * dokumentem přečteným až po převodu zakázky. Tahy běží celé se slepým fakem. Jména a adresy jsou vymyšlené.
 *
 * | Záznam | Po výmazu |
 * |---|---|
 * | odpověď tahu, který vymazaného přečetl a skončil až po výmazu | místo bez obsahu (`erased`) |
 * | vstup příkazu, který pozdní odpověď zapsal | bez obsahu |
 * | shrnutí a věta o změnách složené z pozdní odpovědi | zmizí i ze vstupů; rozdělané se po dočištění neuloží |
 * | odpověď běžícího tahu, který s vymazaným nepracoval | beze změny |
 * | tah o vymazaném, který začal až po výmazu (potvrzení výmazu) | beze změny |
 * | tah z doby před výmazem pořád běží | job se vrátí do fronty; tah z doby po výmazu ho nezdrží |
 * | paměť nástrojů a shrnutí firmy, dokud job čeká | první průchod je smaže, čekání nechá, poslední smaže |
 * | důvod v kroku deníku z tahu o vymazaném | zmizí, krok a jeho ostatní údaje zůstanou |
 * | důvod v kroku tahu o jiném zákazníkovi | beze změny |
 * | tah o dokumentu psaném pro vymazaného, přečteném po převodu zakázky | zmizí |
 * | tah o témž dokumentu po úpravě pro nového zákazníka | beze změny |
 */
uses(CleanDatabase::class);

beforeEach(function () {
    DatabaseClock::reset();
    TradesmanTurns::install();
    Queue::fake();
    $this->scene = Appointments::scene(phone: '731000555');
    $this->company = $this->scene->company;
    $this->ask = function (string $said, string $address, Reply|Closure $answer): void {
        BlindFake::knows((string) RecordAddress::idOf($address), 'záznam z přípravy testu; v rozhovoru ho Bára má z hledání');
        TradesmanTurns::ask($this->scene, $said, [Reply::withToolCall(GetRecordTool::NAME, ['address' => $address]), $answer]);
        Turns::drainEvents();
    };
    $this->erase = function (): void {
        $result = CompanyActions::run($this->company, new ErasePerson($this->scene->customerId), actor: $this->scene->tradesman());
        expect($result->ok())->toBeTrue($result->reason ?? '');
    };
    $this->job = function (int $attempt = 1): EraseTurnLog {
        $job = (new EraseTurnLog($this->company->id, $this->scene->customerId))->withFakeQueueInteractions();
        $job->job->attempts = $attempt;
        app()->call([$job, 'handle']);

        return $job;
    };
    $this->texts = fn (): array => DB::connection(Connections::OWNER)->table('conversation_entries')->where('company_id', $this->company->id)
        ->orderBy('seq')->selectRaw("body->>'text' as text")->pluck('text')->filter()->values()->all();
    $this->inputs = fn (string $type): array => DB::connection(Connections::OWNER)->table('action_invocations')->where('company_id', $this->company->id)
        ->where('command_type', $type)->orderBy('id')->pluck('input')->map(fn (string $input): array => json_decode($input, true))->all();
    $this->system = fn (Action $action): Result => UserContext::run($this->scene->workerId, fn () => app(Actions::class)->run($this->scene->system(), $action));
    $this->erasures = fn (): int => CompanyContext::run($this->company->id, ErasureLedger::count(...));
    $this->do = function (object $action): array {
        $result = Jobs::run($this->company, $action, actor: $this->scene->tradesman());
        expect($result->ok())->toBeTrue($result->reason ?? '');

        return $result->data;
    };
});

it('odpověď tahu, který vymazaného přečetl a skončil až po výmazu, zmizí; tah po výmazu zůstane', function () {
    $answered = [];
    ($this->ask)('Co víš o Horákové?', "people/{$this->scene->customerId}", function () use (&$answered) {
        ($this->erase)();
        $answered = ($this->texts)();

        return Reply::withText('Horáková je z Lipové.');
    });
    expect($answered)->toBe([])
        ->and(($this->texts)())->toBe(['Horáková je z Lipové.']);
    ($this->ask)('Je smazaná?', "people/{$this->scene->customerId}", Reply::withText('Ano, její údaje jsou pryč.'));

    ($this->job)()->assertNotReleased();

    expect(($this->texts)())->toBe(['Je smazaná?', 'Ano, její údaje jsou pryč.'])
        ->and(array_values(array_filter(array_column(array_filter(array_column(($this->inputs)(AppendEntry::class), 'body')), 'text'))))->toBe(['Je smazaná?', 'Ano, její údaje jsou pryč.']);
});

it('shrnutí a věta o změnách z pozdní odpovědi zmizí i ze vstupů a rozdělané se po dočištění neuloží', function () {
    $me = $this->scene->workerId;
    ($this->ask)('Co víš o Horákové?', "people/{$this->scene->customerId}", function () {
        ($this->erase)();

        return Reply::withText('Horáková je z Lipové.');
    });
    $read = ($this->erasures)();
    expect(ConversationSummaries::keep($this->company->id, $me, 1, 2, 'Horáková je z Lipové.')->ok())->toBeTrue()
        ->and(($this->system)(new ReserveChangeSentence($me, '2026-11-09', 20))->ok())->toBeTrue()
        ->and(($this->system)(new KeepChangeSentence($me, str_repeat('a', 64), 'Horáková je z Lipové.', erasuresBefore: $read))->ok())->toBeTrue();

    ($this->job)();

    expect([ConversationSummaries::visible($this->company->id, $me), ChangeSentences::visible($this->company->id, $me)])->toBe([0, 0]);
    // Složené z pozdní odpovědi před dočištěním, uložené až po něm; větě mezitím založila rezervaci jiná příprava.
    expect(($this->system)(new ReserveChangeSentence($me, '2026-11-09', 20))->ok())->toBeTrue()
        ->and(($this->system)(new KeepConversationSummary($me, 1, 2, 'Horáková je z Lipové.', null, null, erasuresBefore: $read))->rejectionCode(''))->toBe('summary_before_erasure')
        ->and(($this->system)(new KeepChangeSentence($me, str_repeat('b', 64), 'Horáková je z Lipové.', erasuresBefore: $read))->rejectionCode(''))->toBe('sentence_before_erasure')
        ->and(ConversationSummaries::visible($this->company->id, $me))->toBe(0)
        ->and(ChangeSentences::kept($this->company->id, $me))->toBeNull()
        ->and([($this->inputs)(KeepConversationSummary::class), ($this->inputs)(KeepChangeSentence::class)])->toBe([[[], []], [[], []]]);
});

it('dočištění po běžících tazích smí pustit jen systém', function () {
    ($this->erase)();
    $erasures = ($this->erasures)();

    $refused = CompanyActions::run($this->company, new EraseLateWrites($this->scene->customerId), actor: $this->scene->tradesman());

    expect($refused->rejectionCode(''))->toBe('not_system')->and(($this->erasures)())->toBe($erasures);
});

it('odpověď běžícího tahu, který s vymazaným nepracoval, zůstane', function () {
    $other = $this->scene->otherCustomer();
    ($this->ask)('Co soused?', "people/{$other->customerId}", function () {
        ($this->erase)();

        return Reply::withText('Souseda máš v lidech.');
    });

    ($this->job)();

    expect(($this->texts)())->toBe(['Co soused?', 'Souseda máš v lidech.']);
});

it('dokud tah z doby před výmazem běží, job se vrací do fronty; tah, který začal po výmazu, ho nezdrží', function () {
    $running = function (): string {
        $id = (string) Str::uuid7();
        DB::connection(Connections::OWNER)->table('assistant_turns')->insert([
            'id' => $id, 'company_id' => $this->company->id, 'mode' => AssistantMode::Tradesman->value, 'subject_type' => 'conversation', 'subject_id' => (string) Str::uuid7(),
            'trigger' => 'message', 'last_input_id' => (string) Str::uuid7(), 'agent_version' => 'test-1', 'state' => 'running',
        ]);

        return $id;
    };
    $before = $running();
    ($this->erase)();
    $running();

    ($this->job)()->assertReleased(60);
    DB::connection(Connections::OWNER)->table('assistant_turns')->where('id', $before)->update(['state' => 'done']);
    ($this->job)()->assertNotReleased();
});

it('čekání na běžící tah nemaže paměť nástrojů ani shrnutí firmy; smaže je první průchod a pak až poslední', function () {
    $me = $this->scene->workerId;
    $other = $this->scene->otherCustomer();
    DB::connection(Connections::OWNER)->table('assistant_turns')->insert([
        'id' => (string) Str::uuid7(), 'company_id' => $this->company->id, 'mode' => AssistantMode::Tradesman->value, 'subject_type' => 'conversation', 'subject_id' => (string) Str::uuid7(),
        'trigger' => 'message', 'last_input_id' => (string) Str::uuid7(), 'agent_version' => 'test-1', 'state' => 'running',
    ]);
    $kept = fn (): array => [
        DB::connection(Connections::OWNER)->table('assistant_tool_records')->where('company_id', $this->company->id)->exists(),
        ConversationSummaries::visible($this->company->id, $me) === 1,
    ];
    ($this->erase)();
    $write = function () use ($me, $other): void {
        ($this->ask)('Co soused?', "people/{$other->customerId}", Reply::withText('Souseda máš v lidech.'));
        expect(ConversationSummaries::keep($this->company->id, $me, 1, 2, 'Řešili jste souseda.')->ok())->toBeTrue();
    };
    $write();
    ($this->job)(1)->assertReleased(60);
    expect($kept())->toBe([false, false]);

    $write();
    $erasures = ($this->erasures)();
    ($this->job)(2)->assertReleased(120);
    ($this->job)(11)->assertReleased(660);
    expect($kept())->toBe([true, true])->and(($this->erasures)())->toBe($erasures);

    ($this->job)(12)->assertNotReleased();
    expect($kept())->toBe([false, false]);
});

it('důvod v kroku deníku zmizí u tahu o vymazaném a zůstane u tahu o jiném zákazníkovi', function (bool $late) {
    $other = $this->scene->otherCustomer();
    $lastTurn = fn (): string => (string) DB::connection(Connections::OWNER)->table('assistant_turns')->where('company_id', $this->company->id)->orderByDesc('id')->value('id');
    $step = fn (string $turnId, string $reason) => expect(app(Steps::class)->record(Actor::system($this->company->id),
        new RecordStep(StepKind::Discarded, result: ['tool' => 'withdraw_message', 'reason' => $reason], turnId: $turnId), "step:{$turnId}")->ok())->toBeTrue();
    ($this->ask)('Co víš o Horákové?', "people/{$this->scene->customerId}", Reply::withText('Horáková je z Lipové.'));
    $his = $lastTurn();
    ($this->ask)('Co soused?', "people/{$other->customerId}", Reply::withText('Souseda máš v lidech.'));
    $step($lastTurn(), 'Soused už zprávu má.');
    // Krok, který tah zapsal až po výmazu, smaže job.
    $late ? ($this->erase)() : null;
    $step($his, 'Horáková píše, že zprávu má.');
    $late ? ($this->job)() : ($this->erase)();

    $results = DB::connection(Connections::OWNER)->table('assistant_steps')->where('company_id', $this->company->id)->orderBy('created_at')->pluck('result')
        ->map(fn (string $result) => json_decode($result, true))->all();
    expect($results)->toEqual([['tool' => 'withdraw_message', 'reason' => 'Soused už zprávu má.'], ['tool' => 'withdraw_message']]);
})->with(['zapsaný před výmazem' => [false], 'zapsaný po výmazu' => [true]]);

it('dokument psaný pro vymazaného a přečtený až po převodu zakázky: tah zmizí, po úpravě pro nového zákazníka zůstane', function () {
    $other = $this->scene->otherCustomer();
    $blocks = fn (string $text): array => [['type' => 'paragraph', 'slots' => ['text' => $text]]];
    // Jeden dokument řemeslník po převodu upraví (zůstane), druhý ne (výmaz ho smaže celý): najít se musí oba.
    [$edited, $kept] = array_map(fn (string $title): string => ($this->do)(new CreatePaper($this->scene->jobId, null, $title, $blocks('Pro Horákovou.')))['paper_id'], ['Dohoda', 'Potvrzení']);
    ($this->do)(new ChangeJobCustomer($this->scene->jobId, $other->customerId, Jobs::load($this->company, $this->scene->jobId)->version));
    ($this->ask)('Co je v dohodě?', "papers/{$edited}", Reply::withText('Dohoda je pro Horákovou.'));
    ($this->ask)('A v potvrzení?', "papers/{$kept}", Reply::withText('Potvrzení je pro Horákovou.'));
    ($this->do)(new EditPaper($edited, 1, blocks: $blocks('Pro souseda.')));
    ($this->ask)('A teď ta dohoda?', "papers/{$edited}", Reply::withText('Dohoda je teď pro souseda.'));

    ($this->erase)();

    expect(($this->texts)())->toBe(['A teď ta dohoda?', 'Dohoda je teď pro souseda.'])
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('papers')->pluck('id')->all()))->toBe([$edited]);
});
