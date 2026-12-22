<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Tradesman\Summaries\ComposeConversationSummary;
use App\Domain\Assistant\Modes\Tradesman\Summaries\ConversationSummaryComposer;
use App\Domain\Assistant\Outgoing\TradesmanAnswer\TradesmanWords;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Events\CompanyRenamed;
use App\Domain\Conversation\Conversation;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\AppAction\AppActionEntries;
use App\Domain\Conversation\Kinds\AppAction\AppActionKind;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Events\EventLog;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\Events\EventTypes;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;
use App\Domain\Events\TellsConversation;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\TurnKey;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Events\RecordEvent;
use Tests\Support\Proposals;
use Tests\Support\Risk\RemoveMembership;
use Tests\Support\Risk\RiskTool;

/*
 * Úkon řemeslníka přímo v aplikaci jako záznam od systému v jeho rozhovoru (#2196, ADR 0049 zásady 5 a 10): Bára o něm
 * ví v dalším tahu, tah nespustí a jeho slova to nejsou. Typ události a příkaz karty jsou testovací dvojníci;
 * skutečné úkony přihlašují vlastní tickety. Konzumenti vidí jen commitnuté události, proto čistá databáze.
 */

/** Přihlášený typ události: den, který řemeslník v aplikaci nechal volný; `silent` = rozhovoru nic neříká. */
final class ToldTestEvent implements TellsConversation
{
    /** Vadný typ: proti kontraktu vyhodí výjimku. */
    public static bool $broken = false;

    /** @var list<int> kolik událostí dostalo každé volání */
    public static array $calls = [];

    public function name(): string
    {
        return 'test.told';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'test';
    }

    public function payload(): array
    {
        return ['day' => Field::date(), 'silent' => Field::boolean()];
    }

    public function toldFacts(array $events): array
    {
        self::$calls[] = count($events);
        if (self::$broken) {
            throw new RuntimeException('Typ selhal.');
        }
        $told = [];
        foreach ($events as $event) {
            if ($event->payload['silent'] === false) {
                $told[$event->id] = ['action' => 'day_left_free', 'day' => $event->payload['day']];
            }
        }

        return $told;
    }
}

/** Akce nástroje Báry, která zapíše tutéž událost. */
final readonly class ToldTestAction implements Action, Free
{
    public function handle(ActionContext $context): array
    {
        return toldAction()->handle($context);
    }
}

/** Příkaz karty, který po schválení zapíše tutéž událost za řemeslníka jako úkon v aplikaci. */
final class ToldTestCommand implements DeferredCommand
{
    public function name(): string
    {
        return 'test_told_command';
    }

    public function validate(array $input, SubjectRef $subject): void {}

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        return app(Actions::class)->run($actor, toldAction(), $command->idempotencyKey);
    }
}

function toldAction(bool $silent = false): RecordEvent
{
    return new RecordEvent(ToldTestEvent::class, (string) Str::uuid7(), ['day' => '2026-11-11', 'silent' => $silent]);
}

uses(CleanDatabase::class);

beforeEach(function () {
    ToldTestEvent::$broken = false;
    ToldTestEvent::$calls = [];
    app()->tag([ToldTestEvent::class], EventsServiceProvider::TYPES);
    app()->tag([ToldTestCommand::class], ProposalsServiceProvider::COMMANDS);
    // Registry jsou singletony: po přidání typu se sestaví znovu. Druh záznamu drží registr typů a subjekt tahu registr druhů.
    foreach ([EventTypes::class, EntryKinds::class, TurnSubjects::class] as $registry) {
        app()->forgetInstance($registry);
    }
    Proposals::registerTestModules();
    TradesmanTurns::install();
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    // Nový kurzor konzumenta začíná od teď: události přípravy ho nezajímají.
    Turns::drainEvents();
});

afterEach(function () {
    RiskTool::reset();
    Turns::repairInserts();
});

/** Aktér `$actor` způsobí přihlášenou událost; vrátí ji, jak leží v logu. */
function toldBy(Appointments $scene, Actor $actor, bool $silent = false): StoredEvent
{
    Appointments::ok(CompanyActions::run($scene->company, toldAction($silent), actor: $actor));

    return lastTold($scene);
}

function lastTold(Appointments $scene): StoredEvent
{
    return CompanyContext::run($scene->company->id, fn () => app(EventLog::class)->find((int) DB::table('domain_events')->where('type', 'test.told')->max('seq')));
}

/** @return list<string> ID událostí, ke kterým má rozhovor řemeslníka scény záznam úkonu */
function appActions(Appointments $scene): array
{
    return array_values(array_map(fn (array $entry) => $entry[1]['event_id'], array_filter(TradesmanTurns::entries($scene), fn (array $entry) => $entry[0] === 'app_action')));
}

/** @return array<string, mixed> rozhovor, jak ho dostane model v dalším tahu řemeslníka */
function nextConversation(Appointments $scene, string $text = 'Co je nového?'): array
{
    return TradesmanTurns::subject(TradesmanTurns::ask($scene, $text, [Reply::withText('Nic.')])->prompts()[0]->system)['conversation'];
}

it('úkon řemeslníka v aplikaci dostane jeden záznam v jeho rozhovoru a tah nespustí', function () {
    $event = toldBy($this->scene, $this->scene->tradesman());
    Turns::drainEvents();

    expect($event->direct)->toBeTrue()
        ->and(TradesmanTurns::entries($this->scene))->toEqual([['app_action', ['event_id' => $event->id]]]);
    Queue::assertNotPushed(RunAssistantTurn::class);
});

it('tatáž událost od někoho jiného než řemeslníka samotného záznam nedostane', function (Closure $actor) {
    $other = toldBy($this->scene, $actor($this->scene));
    $own = toldBy($this->scene, $this->scene->tradesman());
    Turns::drainEvents();

    expect($other->id)->not->toBe($own->id)
        ->and(appActions($this->scene))->toBe([$own->id]);
})->with([
    'Bára za řemeslníka, bez stropu' => [fn (Appointments $scene) => $scene->assistantFor()],
    'Bára za řemeslníka, pod stropem' => [fn (Appointments $scene) => $scene->assistantFor()->under(VerdictCeiling::explicit())],
    'Bára sama' => [fn (Appointments $scene) => $scene->assistant()],
    'systém' => [fn (Appointments $scene) => $scene->system()],
    'řemeslník pod stropem' => [fn (Appointments $scene) => $scene->tradesman()->under(VerdictCeiling::explicit())],
]);

it('schválená karta provede příkaz za řemeslníka, ale úkon v aplikaci to není', function () {
    $company = $this->scene->company;
    $card = Proposals::approval($company, Proposals::room($company), ['type' => 'test_told_command', 'input' => []]);
    Turns::drainEvents();
    Proposals::answer($company, $this->scene->workerId, $card, ['decision' => 'approve']);
    Turns::drainEvents();
    $event = lastTold($this->scene);
    $own = toldBy($this->scene, $this->scene->tradesman());
    Turns::drainEvents();

    expect([$event->actorKind, $event->actorId, $event->direct])->toBe(['tradesman', $this->scene->workerId, false])
        ->and(appActions($this->scene))->toBe([$own->id]);
});

it('nástroj Báry, který projde branou a zapíše tutéž událost, úkon v aplikaci není', function () {
    RiskTool::register(['test_told' => ToldTestAction::class]);
    // Režim se sestaví znovu s novým nástrojem.
    TradesmanTurns::install();
    TradesmanTurns::ask($this->scene, 'Nech mi ve středu volno.', [Reply::withToolCall('test_told', [], id: 'call_told'), Reply::withText('Hotovo.')]);
    $event = lastTold($this->scene);
    $own = toldBy($this->scene, $this->scene->tradesman());
    Turns::drainEvents();

    expect([$event->actorKind, $event->actorId, $event->direct])->toBe(['assistant', $this->scene->workerId, false])
        ->and(appActions($this->scene))->toBe([$own->id]);
});

it('kdo mezitím přestal být členem, záznam nedostane a další události firmy se zpracují', function () {
    $colleague = Proposals::tradesman($this->scene->company);
    toldBy($this->scene, $this->scene->tradesman());
    Appointments::ok(CompanyActions::run($this->scene->company, new RemoveMembership($this->scene->workerId)));
    toldBy($this->scene, Actor::tradesman($this->scene->company->id, $colleague));
    Turns::drainEvents();

    expect(Conversations::visible($this->scene->company, $this->scene->workerId))->toBe(0)
        ->and(Conversations::visible($this->scene->company, $colleague))->toBe(1);
});

it('úkon v jedné firmě nezaloží nic v rozhovoru téhož člověka v jiné firmě', function () {
    [$a, $b] = Companies::two();
    $user = Companies::memberOfBoth($a, $b);
    toldBy(Appointments::scene($a, workerId: $user->id), Actor::tradesman($a->id, $user->id));
    Turns::drainEvents();

    expect(Conversations::visible($a, $user->id))->toBe(1)
        ->and(Conversations::visible($b, $user->id))->toBe(0);
});

it('nepřihlášený typ události záznam nedostane', function () {
    Appointments::ok(CompanyActions::run($this->scene->company, new RecordEvent(CompanyRenamed::class, $this->scene->company->id, ['version' => 2]), actor: $this->scene->tradesman()));
    Turns::drainEvents();

    expect(TradesmanTurns::entries($this->scene))->toBe([]);
});

it('opakované zpracování téže události druhý záznam nezaloží', function () {
    $event = toldBy($this->scene, $this->scene->tradesman());
    Turns::drainEvents();
    foreach (range(1, 2) as $ignored) {
        CompanyContext::run($this->scene->company->id, fn () => app(AppActionEntries::class)->handle($event));
    }

    expect(appActions($this->scene))->toBe([$event->id]);
});

it('v dalším tahu Bára o úkonu ví z historie; vstupem tahu není a nenese id', function () {
    toldBy($this->scene, $this->scene->tradesman());
    Turns::drainEvents();

    $model = TradesmanTurns::ask($this->scene, 'Co je nového?', [Reply::withText('Nic.')]);
    $inputs = json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR);

    expect(TradesmanTurns::subject($model->prompts()[0]->system)['conversation']['history'])->toEqual([
        ['author' => 'assistant', 'at' => '2026-11-09T10:00:00+01:00', 'tradesman_in_app' => ['action' => 'day_left_free', 'day' => '2026-11-11']],
    ])->and(array_column($inputs, 'body'))->toBe(['Co je nového?']);
});

it('úkon nejsou jeho slova: nejsou v nich v tomto tahu ani v dřívějších', function () {
    TradesmanTurns::ask($this->scene, 'Ve středu mám volno.', [Reply::withText('Dobře.')]);
    toldBy($this->scene, $this->scene->tradesman());
    Turns::drainEvents();
    TradesmanTurns::ask($this->scene, 'Co je nového?', [Reply::withText('Nic.')]);
    $first = TradesmanTurns::entries($this->scene)[0][1]['text'];
    // Úkon i mezi vstupy tahu: rozsah tahu začíná před ním a končí poslední zprávou.
    toldBy($this->scene, $this->scene->tradesman());
    Turns::drainEvents();
    $company = $this->scene->company->id;
    $last = Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'A zítra?'])->data['entry_id'];
    $after = UserContext::run($this->scene->workerId, fn () => CompanyContext::run($company, fn () => ConversationEntry::query()->where('kind', 'text_assistant')->orderByDesc('seq')->value('id')));
    $turn = new AssistantTurn((string) Str::uuid7(), $company, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, $after, $last, 'test-1', CarbonImmutable::now());
    $said = app(HisWordsInTurn::class)->inputs(new ToolRun($turn, TurnKey::call($turn->id, 1, 0), $this->scene->assistantFor()));
    $inputs = CompanyContext::run($company, fn () => app(ConversationTurnSubject::class)->inputs($this->scene->workerId, [], $after, $last, resume: true));

    expect($first)->toBe('Ve středu mám volno.')
        ->and(array_map(fn (TurnInput $input) => $input->body, $said))->toBe(['A zítra?'])
        ->and(array_column(app(TradesmanWords::class)->of($turn, $inputs)['tradesman_earlier'], 'text'))->toBe(['Ve středu mám volno.', 'Co je nového?']);
});

it('úkon není věc dne a aplikace z něj nic neukáže', function () {
    Conversations::assistantText($this->scene->company, $this->scene->workerId);
    toldBy($this->scene, $this->scene->tradesman());
    Turns::drainEvents();

    $things = UserContext::run($this->scene->workerId, fn () => CompanyContext::run($this->scene->company->id, fn () => app(Conversation::class)->folded(app(Conversation::class)->today())->things));

    expect($things)->toBe(1)
        ->and(TradesmanTurns::api($this->scene)[1])->toMatchArray(['kind' => 'app_action', 'author' => 'assistant', 'text' => null, 'block' => null, 'proposal_id' => null, 'step_id' => null, 'thinking' => null]);
});

it('úkon vidí jen rozhovor toho, kdo ho udělal: kolega ani čtení bez uživatele (tah zákazníka) ne', function () {
    $colleague = Proposals::tradesman($this->scene->company);
    toldBy($this->scene, $this->scene->tradesman());
    Turns::drainEvents();

    expect(Conversations::visible($this->scene->company, $this->scene->workerId))->toBe(1)
        ->and(Conversations::visible($this->scene->company, $colleague))->toBe(0)
        ->and(CompanyActions::count($this->scene->company, 'conversation_entries'))->toBe(0);
});

it('událost, o které typ nic neříká, záznam nedostane', function () {
    toldBy($this->scene, $this->scene->tradesman(), silent: true);
    $own = toldBy($this->scene, $this->scene->tradesman());
    Turns::drainEvents();

    expect(appActions($this->scene))->toBe([$own->id]);
});

it('zapsaný úkon, jehož událost v logu není nebo typ už přihlášený není, je v historii bez faktů', function () {
    Appointments::ok(CompanyActions::run($this->scene->company, new RecordEvent(CompanyRenamed::class, $this->scene->company->id, ['version' => 2]), actor: $this->scene->tradesman()));
    $unsubscribed = CompanyContext::run($this->scene->company->id, fn () => DB::table('domain_events')->where('type', 'company.renamed')->value('id'));
    foreach ([(string) Str::uuid7(), $unsubscribed] as $eventId) {
        Appointments::ok(Conversations::append($this->scene->system(), $this->scene->workerId, 'app_action', ['event_id' => $eventId]));
    }

    Exceptions::fake();

    $bare = ['author' => 'assistant', 'at' => '2026-11-09T10:00:00+01:00'];
    $facts = UserContext::run($this->scene->workerId, fn () => CompanyContext::run($this->scene->company->id, fn () => app(AppActionKind::class)->facts(array_values(ConversationEntry::query()->orderBy('seq')->get()->all()))));

    // Druh záznam bez faktů vynechá (kontrakt `EntryFacts`), neposílá prázdný klíč.
    expect($facts)->toBe([])
        ->and(nextConversation($this->scene)['history'])->toEqual([$bare, $bare]);
    Exceptions::assertNothingReported();
});

it('typ, který při čtení vyhodí výjimku, tah neshodí: chyba se nahlásí a fakta chybí', function () {
    toldBy($this->scene, $this->scene->tradesman());
    Turns::drainEvents();
    ToldTestEvent::$broken = true;
    Exceptions::fake();

    expect(nextConversation($this->scene)['history'])->toEqual([['author' => 'assistant', 'at' => '2026-11-09T10:00:00+01:00']])
        ->and(TradesmanTurns::entries($this->scene)[2])->toEqual(['text_assistant', ['text' => 'Nic.']]);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Typ selhal.');
});

it('úkony se do prahu shrnutí nepočítají: shrnutí spustí až řeč', function () {
    config(['ai.conversation_summary.enabled' => true]);
    Conversations::assistantTexts($this->scene->company, $this->scene->workerId, ConversationSummaryComposer::THRESHOLD - 1);
    foreach (range(1, 3) as $ignored) {
        toldBy($this->scene, $this->scene->tradesman());
    }
    Turns::drainEvents();
    Queue::assertNotPushed(ComposeConversationSummary::class);

    Conversations::assistantText($this->scene->company, $this->scene->workerId);
    Turns::drainEvents();

    Queue::assertPushed(ComposeConversationSummary::class, 1);
});

it('dávka úkonů nad strop skupiny krok ani kartu z okna nevytlačí, mezi vynechané kroky Báry se nepočítá a typ ji čte najednou', function () {
    $company = $this->scene->company;
    $step = app(Steps::class)->record($this->scene->system(), new RecordStep(StepKind::Did), 'step:1')->data['step_id'];
    Appointments::ok(Conversations::append($this->scene->system(), $this->scene->workerId, 'step_ref', [], stepId: $step));
    $card = Proposals::question($company, Proposals::room($company));
    Appointments::ok(Conversations::append($this->scene->assistantFor(), $this->scene->workerId, 'proposal_ref', [], proposalId: $card));
    foreach (range(1, ConversationTurnSubject::HISTORY_LIMIT + 5) as $ignored) {
        toldBy($this->scene, $this->scene->tradesman());
    }
    Turns::drainEvents();

    ToldTestEvent::$calls = [];
    $conversation = nextConversation($this->scene);

    expect(array_column($conversation['history'], 'tradesman_in_app'))->toHaveCount(ConversationTurnSubject::HISTORY_LIMIT)
        ->and(array_column($conversation['history'], 'step'))->toHaveCount(1)
        ->and(array_column($conversation['history'], 'proposal_id'))->toBe([$card])
        ->and($conversation)->not->toHaveKey('omitted_steps')
        ->and(array_values(array_unique(ToldTestEvent::$calls)))->toBe([ConversationTurnSubject::HISTORY_LIMIT]);
});
