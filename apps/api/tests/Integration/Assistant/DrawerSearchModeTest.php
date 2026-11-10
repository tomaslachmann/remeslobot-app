<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Stream\TextDelta;
use App\Domain\Ai\Stream\ToolCallStart;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\DrawerSearch\DrawerSearchTurnSubject;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Drawer\Searches\Actions\AdvanceDrawerSearch;
use App\Domain\Drawer\Searches\DrawerSearch;
use App\Domain\Drawer\Searches\DrawerSearchState;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\Turns;
use Tests\Support\CheckConstraints;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;

/*
 * Tah hledání ze Šuplíku (#896, část B rozděleného #845): řemeslník se zeptá z lišty v Šuplíku
 * a Bára mu odpoví tam, větou u hledání; do rozhovoru nejde nic a předání nevznikne nikdy, ani
 * když tah skončí zálohou. Hledání vidí jen ten, kdo se ptal. Tabulka testů schválená zakladatelem
 * 9. 11. 2026 (#845): konec textem uloží větu bez záznamů, strop volání větu zálohy bez předání
 * do rozhovoru. Hledání si testy zakládají samy, `StartDrawerSearch` přijde s API (#848).
 */

uses(CleanDatabase::class);

const DRAWER_FALLBACK = 'Teď jsem to nedohledala, zkus to říct jinak.';

/** Otázka uživatele `$userId` z lišty v Šuplíku firmy `$companyId`, zapsaná rovnou jeho jménem. */
function drawerQuestion(string $companyId, string $userId, string $question, ?string $section = 'people'): string
{
    $insert = new class(['user_id' => $userId, 'question' => $question, 'section' => $section]) implements Action, Free
    {
        /** @param  array<string, mixed>  $row */
        public function __construct(public array $row) {}

        public function handle(ActionContext $context): array
        {
            return ['id' => DrawerSearch::query()->create($this->row)->id];
        }
    };

    return UserContext::run($userId, fn () => app(Actions::class)->run(Actor::system($companyId), $insert)->data['id']);
}

/** Jeden běh tahu nad hledáním řemeslníka scény, jak ho pouští job. */
function runDrawerQuestionTurn(Appointments $scene): bool
{
    return app(AssistantTurns::class)->run($scene->company->id, DrawerSearchTurnSubject::NAME, $scene->workerId, AssistantMode::DrawerSearch);
}

/** Hledání tak, jak ho vidí `$userId` ve firmě `$companyId`. */
function drawerQuestionSeenBy(string $companyId, string $userId, string $searchId): ?DrawerSearch
{
    return UserContext::run($userId, fn () => CompanyContext::run($companyId, fn () => DrawerSearch::query()->find($searchId)));
}

function drawerQuestionOf(Appointments $scene, string $searchId): DrawerSearch
{
    return drawerQuestionSeenBy($scene->company->id, $scene->workerId, $searchId) ?? throw new LogicException('Hledání není.');
}

/** Řemeslník hledání zrušil (zápis mimo akci, zrušení samo přijde s #848). */
function cancelDrawerQuestion(string $searchId): void
{
    DB::connection(Connections::OWNER)->table('drawer_searches')->where('id', $searchId)->update(['cancelled_at' => now()]);
}

function conversationEntryCount(string $companyId): int
{
    return DB::connection(Connections::OWNER)->table('conversation_entries')->where('company_id', $companyId)->count();
}

it('otázka z přihrádky Lidé: Bára se podívá do šuplíku, řekne, kde hledá, a odpoví větou u hledání bez záznamů', function () {
    ['scene' => $scene] = RecordTools::scene();
    $id = drawerQuestion($scene->company->id, $scene->workerId, 'Který Novák měl ten kotel?');

    $model = FakeModel::swap([
        Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people']], text: 'Kouknu se do lidí.', id: 'call_search'),
        Reply::withText('Nováky máš tři: myslíš Adama, Bedřicha, nebo Cyrila?'),
    ]);
    $pending = runDrawerQuestionTurn($scene);

    $search = drawerQuestionOf($scene, $id);
    [$turn] = Turns::all($scene->company);
    [$first] = $model->prompts();
    [$found] = RecordTools::results($model);

    expect($pending)->toBeFalse()
        ->and($search->state)->toBe(DrawerSearchState::Done)
        ->and($search->answer)->toEqual(['sentence' => 'Nováky máš tři: myslíš Adama, Bedřicha, nebo Cyrila?', 'records' => []])
        ->and($search->status_text)->toBe('Kouknu se do lidí.')
        ->and($search->turn_id)->toBe($turn->id)
        ->and([$turn->mode, $turn->state, $turn->last_input_id])->toBe(['drawer_search', 'done', $id])
        // Bára ví jen otázku a přihrádku s jejími druhy; čte za toho, kdo se ptá.
        ->and(Turns::inputsOf($first))->toContain('Který Novák měl ten kotel?')->toContain('"source":"drawer"')
        ->and($first->system)->toContain('"section": "people"')->toContain('"section_kinds"')->not->toContain('history')
        ->and(array_map(fn ($tool) => $tool->name, $first->tools))->toBe(['get_record', 'list_records', 'search_records'])
        ->and($found['error'])->toBeFalse()
        ->and(RecordTools::body($found['text'])['count'])->toBe(3)
        // Odpověď zůstává v Šuplíku: žádný záznam rozhovoru, žádné předání.
        ->and(conversationEntryCount($scene->company->id))->toBe(0)
        ->and(Turns::handoffs($scene->company))->toBe([]);
});

it('každá otázka má vlastní tah a odpověď, v pořadí, jak je řemeslník položil; otázka z celého šuplíku přihrádku nemá', function () {
    ['scene' => $scene] = RecordTools::scene();
    $first = drawerQuestion($scene->company->id, $scene->workerId, 'Kde je ta faktura za bazén?', section: null);
    $second = drawerQuestion($scene->company->id, $scene->workerId, 'A za saunu?', section: null);

    $model = FakeModel::swap([Reply::withText('V šuplíku nic takového není.'), Reply::withText('Ani tu tam nemáš.')]);
    $pending = [runDrawerQuestionTurn($scene), runDrawerQuestionTurn($scene)];

    expect($pending)->toBe([true, false])
        ->and(drawerQuestionOf($scene, $first)->answer)->toEqual(['sentence' => 'V šuplíku nic takového není.', 'records' => []])
        ->and(drawerQuestionOf($scene, $first)->status_text)->toBeNull()
        ->and(drawerQuestionOf($scene, $second)->answer['sentence'])->toBe('Ani tu tam nemáš.')
        ->and(Turns::inputsOf($model->prompts()[0]))->toContain('bazén')->not->toContain('saunu')
        ->and($model->prompts()[0]->system)->not->toContain('"section"');
});

it('strop volání: řemeslník dostane v Šuplíku větu zálohy, předání do rozhovoru nevznikne a stav to říká', function () {
    ['scene' => $scene, 'customers' => [$adam]] = RecordTools::scene();
    $id = drawerQuestion($scene->company->id, $scene->workerId, 'Co všechno mám o Novákovi?');
    $limit = app(TurnModes::class)->of(AssistantMode::DrawerSearch)->toolCallLimit();

    $model = FakeModel::swap(array_map(
        fn (int $call) => Reply::withToolCall(GetRecordTool::NAME, ['address' => "people/{$adam->customerId}"], id: "call_{$call}"),
        range(1, $limit),
    ));
    runDrawerQuestionTurn($scene);

    $search = drawerQuestionOf($scene, $id);

    expect($limit)->toBe(12)
        ->and($model->remaining())->toBe(0)
        ->and($search->state)->toBe(DrawerSearchState::Failed)
        ->and($search->answer)->toEqual(['sentence' => DRAWER_FALLBACK, 'records' => []])
        ->and(Turns::all($scene->company)[0]->state)->toBe('done')
        ->and(Turns::handoffs($scene->company))->toBe([])
        ->and(conversationEntryCount($scene->company->id))->toBe(0)
        // Otázka je vyřízená: další tah nad ní nevznikne.
        ->and(runDrawerQuestionTurn($scene))->toBeFalse()
        ->and(Turns::all($scene->company))->toHaveCount(1);
});

it('když Bára nenapíše nic, řemeslník dostane větu zálohy a stav říká, že to nedohledala', function () {
    ['scene' => $scene] = RecordTools::scene();
    $id = drawerQuestion($scene->company->id, $scene->workerId, 'Kdy jsem byl u Nováka?');
    FakeModel::swap([Reply::withText('  ')]);

    runDrawerQuestionTurn($scene);

    expect(drawerQuestionOf($scene, $id)->state)->toBe(DrawerSearchState::Failed)
        ->and(drawerQuestionOf($scene, $id)->answer)->toEqual(['sentence' => DRAWER_FALLBACK, 'records' => []])
        ->and(Turns::handoffs($scene->company))->toBe([]);
});

it('tah ukončený poslední pojistkou hledání nenechá viset: čtení ho dorovná větou zálohy, bez předání', function () {
    ['scene' => $scene] = RecordTools::scene();
    $id = drawerQuestion($scene->company->id, $scene->workerId, 'Kdy jsem byl u Nováka?');
    $caughtUp = fn (): DrawerSearch => UserContext::run($scene->workerId, fn () => CompanyContext::run($scene->company->id, fn () => DrawerSearch::query()->findOrFail($id)->caughtUp()));
    FakeModel::swap([fn () => throw new RuntimeException('model spadl')]);

    // Dokud tah běží, hledání pořád hledá a čtení na něj nesahá.
    expect(fn () => runDrawerQuestionTurn($scene))->toThrow(TurnFailed::class);
    $running = $caughtUp();
    $turn = Turns::all($scene->company)[0];
    app(AssistantTurns::class)->lastResort($scene->company->id, DrawerSearchTurnSubject::NAME, $scene->workerId, AssistantMode::DrawerSearch, $turn->id, 1, FallbackReason::RetriesExhausted);
    $stuck = drawerQuestionOf($scene, $id);
    $settled = $caughtUp();

    expect($running->state)->toBe(DrawerSearchState::Searching)
        ->and($stuck->state)->toBe(DrawerSearchState::Searching)
        ->and(Turns::all($scene->company)[0]->state)->toBe('failed')
        ->and($settled->state)->toBe(DrawerSearchState::Failed)
        ->and($settled->answer)->toEqual(['sentence' => DRAWER_FALLBACK, 'records' => []])
        ->and(drawerQuestionOf($scene, $id)->state)->toBe(DrawerSearchState::Failed)
        ->and(Turns::handoffs($scene->company))->toBe([]);
});

it('hledání, které už skončilo, pozdní zápis nepřepíše', function () {
    ['scene' => $scene] = RecordTools::scene();
    $id = drawerQuestion($scene->company->id, $scene->workerId, 'Kdy jsem byl u Nováka?');
    FakeModel::swap([Reply::withText('Naposledy v září.')]);
    runDrawerQuestionTurn($scene);

    $late = UserContext::run($scene->workerId, fn () => app(Actions::class)->run($scene->assistantFor(), AdvanceDrawerSearch::failed($id, null)));

    expect($late->data)->toBe(['state' => 'done'])
        ->and(drawerQuestionOf($scene, $id)->answer['sentence'])->toBe('Naposledy v září.');
});

it('zrušené hledání Bára nezačne a zrušené za běhu nedokončí: nic se k němu nezapíše, ani čtením', function (Closure $replies, string $turnState, int $unused) {
    ['scene' => $scene] = RecordTools::scene();
    $id = drawerQuestion($scene->company->id, $scene->workerId, 'Kdy jsem byl u Nováka?');
    $model = FakeModel::swap($replies($id));

    runDrawerQuestionTurn($scene);
    $read = UserContext::run($scene->workerId, fn () => CompanyContext::run($scene->company->id, fn () => DrawerSearch::query()->findOrFail($id)->caughtUp()));

    expect(array_column(Turns::all($scene->company), 'state'))->toBe($turnState === '' ? [] : [$turnState])
        ->and($model->remaining())->toBe($unused)
        ->and([$read->state, $read->answer, $read->status_text])->toBe([DrawerSearchState::Searching, null, null])
        ->and($read->cancelled_at)->not->toBeNull()
        ->and(Turns::handoffs($scene->company))->toBe([]);
})->with([
    'zrušené před tahem: tah nevznikne' => [function (string $id): array {
        cancelDrawerQuestion($id);

        return [Reply::withText('Naposledy v září.')];
    }, '', 1],
    'zrušené, než Bára sáhla po nástroji: nástroj neběží a model se už nevolá' => [fn (string $id): array => [
        function () use ($id): Reply {
            cancelDrawerQuestion($id);

            return Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Novák'], text: 'Kouknu se do lidí.', id: 'call_search');
        },
        Reply::withText('Naposledy v září.'),
    ], 'done', 1],
    'zrušené, než Bára odpověděla: odpověď se nezapíše' => [fn (string $id): array => [
        function () use ($id): Reply {
            cancelDrawerQuestion($id);

            return Reply::withText('Naposledy v září.');
        },
    ], 'done', 0],
]);

it('stav hledání, který se nezapíše, tah neshodí: Bára se o zápis pokusí a jde dál', function () {
    ['scene' => $scene] = RecordTools::scene();
    $turn = new AssistantTurn((string) Str::uuid7(), $scene->company->id, AssistantMode::DrawerSearch, DrawerSearchTurnSubject::NAME, $scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $stream = app(TurnModes::class)->of(AssistantMode::DrawerSearch)->stream($turn);
    Log::spy();

    $stream(new TextDelta('Kouknu se do lidí.'));
    $stream(new ToolCallStart('call_1', 1, SearchRecordsTool::NAME));

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $message === 'Stav hledání v šuplíku se nezapsal.'
        && $context['turn_id'] === $turn->id && $context['exception'] instanceof ModelNotFoundException);
});

it('člen, kterému mezitím skončilo členství, za sebe Báru nemá: model se nevolá, nic se nečte ani nezapíše', function () {
    ['scene' => $scene] = RecordTools::scene();
    $id = drawerQuestion($scene->company->id, $scene->workerId, 'Kdy jsem byl u Nováka?');
    $model = FakeModel::swap([Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Novák'], id: 'call_search')]);
    DB::connection(Connections::OWNER)->table('memberships')->where('user_id', $scene->workerId)->update(['state' => 'pending']);

    expect(fn () => runDrawerQuestionTurn($scene))->toThrow(TurnFailed::class);
    $turn = Turns::all($scene->company)[0];
    // Ani záloha po vyčerpaných pokusech za něj k hledání nic nezapíše a předání nevznikne.
    app(AssistantTurns::class)->abandon($scene->company->id, DrawerSearchTurnSubject::NAME, $scene->workerId, AssistantMode::DrawerSearch, $turn->id, 1, FallbackReason::RetriesExhausted);

    expect($model->prompts())->toBe([])
        ->and(drawerQuestionOf($scene, $id)->answer)->toBeNull()
        ->and(Turns::all($scene->company)[0]->state)->toBe('failed')
        ->and(Turns::handoffs($scene->company))->toBe([]);
});

it('hledání vidí jen ten, kdo se ptal: kolega ani jiná firma ho nepřečtou, tah nad ním nezačne a zápis ho nenajde', function () {
    ['scene' => $a] = RecordTools::scene();
    [$b] = RecordTools::otherCompany($a);
    $colleague = Proposals::tradesman($a->company);
    $id = drawerQuestion($a->company->id, $a->workerId, 'Kdy jsem byl u Nováka?');
    $model = FakeModel::swap([Reply::withText('Naposledy v září.')]);
    $asColleague = new Appointments($a->company, $colleague, $a->customerId, $a->jobId);
    $write = fn (Appointments $scene) => fn () => UserContext::run($scene->workerId, fn () => app(Actions::class)->run($scene->assistantFor(), AdvanceDrawerSearch::answered($id, (string) Str::uuid7(), 'Cizí věta.')));

    expect(drawerQuestionSeenBy($a->company->id, $a->workerId, $id))->not->toBeNull()
        ->and(drawerQuestionSeenBy($a->company->id, $colleague, $id))->toBeNull()
        ->and(drawerQuestionSeenBy($b->company->id, $a->workerId, $id))->toBeNull()
        ->and(runDrawerQuestionTurn($asColleague))->toBeFalse()
        ->and(runDrawerQuestionTurn($b))->toBeFalse()
        ->and($model->remaining())->toBe(1)
        ->and(Turns::all($a->company))->toBe([])
        ->and(Turns::all($b->company))->toBe([])
        ->and($write($asColleague))->toThrow(ModelNotFoundException::class)
        ->and($write($b))->toThrow(ModelNotFoundException::class)
        ->and(drawerQuestionOf($a, $id)->answer)->toBeNull();
});

it('k hledání zapisuje jen Bára za toho, kdo se ptal: řemeslník sám ani systém ne', function (Closure $actor) {
    ['scene' => $scene] = RecordTools::scene();
    $id = drawerQuestion($scene->company->id, $scene->workerId, 'Kdy jsem byl u Nováka?');

    $result = UserContext::run($scene->workerId, fn () => app(Actions::class)->run($actor($scene), AdvanceDrawerSearch::answered($id, (string) Str::uuid7(), 'Naposledy v září.')));

    expect($result->ok())->toBeFalse()
        ->and($result->reason)->toBe('Hledání posouvá jen Bára za toho, kdo se ptal.')
        ->and(drawerQuestionOf($scene, $id)->answer)->toBeNull();
})->with([
    'řemeslník' => [fn (Appointments $scene) => $scene->tradesman()],
    'systém' => [fn (Appointments $scene) => $scene->system()],
]);

it('databáze sama odmítne hledání člověka, který ve firmě není', function () {
    ['scene' => $a] = RecordTools::scene();
    $stranger = Proposals::tradesman(Companies::create('Cizí firma'));

    expect(fn () => drawerQuestion($a->company->id, $stranger, 'Kdy jsem byl u Nováka?'))->toThrow(QueryException::class);
});

it('stavy hledání a režimy tahu v databázi odpovídají kódu', function () {
    expect(CheckConstraints::values('drawer_searches_state_check'))->toEqualCanonicalizing(array_column(DrawerSearchState::cases(), 'value'))
        ->and(CheckConstraints::values('assistant_turns_mode_check'))->toEqualCanonicalizing(array_column(AssistantMode::cases(), 'value'));
});
