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
use App\Domain\Assistant\Modes\DrawerSearch\DrawerSearchMode;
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
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;

/*
 * Tah hledání ze Šuplíku (#896, část B rozděleného #845): řemeslník se zeptá z lišty v Šuplíku
 * a Bára mu odpoví tam, větou u hledání; do rozhovoru nejde nic a předání nevznikne nikdy, ani
 * když tah skončí zálohou. Tabulka testů schválená zakladatelem 9. 11. 2026 (#845): konec textem
 * uloží větu bez záznamů, strop volání větu zálohy bez předání do rozhovoru.
 * Hledání si testy zakládají samy, `StartDrawerSearch` přijde s API (#848).
 */

uses(CleanDatabase::class);

/**
 * Hledání uživatele `$userId` ve firmě `$companyId` zapsané rovnou.
 *
 * @param  array<string, mixed>  $extra
 */
function drawerSearch(string $companyId, string $userId, string $question, ?string $section = 'people', array $extra = []): string
{
    $insert = new class(['user_id' => $userId, 'question' => $question, 'section' => $section, ...$extra]) implements Action, Free
    {
        /** @param  array<string, mixed>  $row */
        public function __construct(public array $row) {}

        public function handle(ActionContext $context): array
        {
            return ['id' => DrawerSearch::query()->create($this->row)->id];
        }
    };

    return app(Actions::class)->run(Actor::system($companyId), $insert)->data['id'];
}

function runDrawerSearch(string $companyId, string $searchId): bool
{
    return app(AssistantTurns::class)->run($companyId, DrawerSearchTurnSubject::NAME, $searchId, AssistantMode::DrawerSearch);
}

function loadDrawerSearch(string $companyId, string $searchId): ?DrawerSearch
{
    return CompanyContext::run($companyId, fn () => DrawerSearch::query()->find($searchId));
}

function conversationEntries(string $companyId): int
{
    return DB::connection(Connections::OWNER)->table('conversation_entries')->where('company_id', $companyId)->count();
}

it('otázka z přihrádky Lidé: Bára se podívá do šuplíku, řekne, kde hledá, a odpoví větou u hledání bez záznamů', function () {
    ['scene' => $scene] = RecordTools::scene();
    $id = drawerSearch($scene->company->id, $scene->workerId, 'Který Novák měl ten kotel?');

    $model = FakeModel::swap([
        Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people']], text: 'Kouknu se do lidí.', id: 'call_search'),
        Reply::withText('Nováky máš tři: myslíš Adama, Bedřicha, nebo Cyrila?'),
    ]);
    $pending = runDrawerSearch($scene->company->id, $id);

    $search = loadDrawerSearch($scene->company->id, $id);
    [$turn] = Turns::all($scene->company);
    [$first] = $model->prompts();
    [$found] = RecordTools::results($model);

    expect($pending)->toBeFalse()
        ->and($search->state)->toBe(DrawerSearchState::Done)
        ->and($search->answer)->toEqual(['sentence' => 'Nováky máš tři: myslíš Adama, Bedřicha, nebo Cyrila?', 'records' => []])
        ->and($search->status_text)->toBe('Kouknu se do lidí.')
        ->and($search->turn_id)->toBe($turn->id)
        ->and([$turn->mode, $turn->state])->toBe(['drawer_search', 'done'])
        // Bára ví jen otázku a přihrádku s jejími druhy; čte za toho, kdo se ptá.
        ->and(Turns::inputsOf($first))->toContain('Který Novák měl ten kotel?')->toContain('"source":"drawer"')
        ->and($first->system)->toContain('"section": "people"')->toContain('"section_kinds"')->not->toContain('history')
        ->and(array_map(fn ($tool) => $tool->name, $first->tools))->toBe(['get_record', 'list_records', 'search_records'])
        ->and($found['error'])->toBeFalse()
        ->and(RecordTools::body($found['text'])['count'])->toBe(3)
        // Odpověď zůstává v Šuplíku: žádný záznam rozhovoru, žádné předání.
        ->and(conversationEntries($scene->company->id))->toBe(0)
        ->and(Turns::handoffs($scene->company))->toBe([]);
});

it('otázka z celého šuplíku nemá přihrádku a „nic takového není“ je věta bez záznamů', function () {
    ['scene' => $scene] = RecordTools::scene();
    $id = drawerSearch($scene->company->id, $scene->workerId, 'Kde je ta faktura za bazén?', section: null);

    $model = FakeModel::swap([Reply::withText('V šuplíku nic takového není.')]);
    runDrawerSearch($scene->company->id, $id);

    $search = loadDrawerSearch($scene->company->id, $id);

    expect($search->state)->toBe(DrawerSearchState::Done)
        ->and($search->answer)->toEqual(['sentence' => 'V šuplíku nic takového není.', 'records' => []])
        ->and($search->status_text)->toBeNull()
        ->and($model->prompts()[0]->system)->not->toContain('"section"');
});

it('strop volání: řemeslník dostane v Šuplíku větu zálohy, předání do rozhovoru nevznikne a stav to říká', function () {
    ['scene' => $scene, 'customers' => [$adam]] = RecordTools::scene();
    $id = drawerSearch($scene->company->id, $scene->workerId, 'Co všechno mám o Novákovi?');
    $limit = app(TurnModes::class)->of(AssistantMode::DrawerSearch)->toolCallLimit();

    $model = FakeModel::swap(array_map(
        fn (int $call) => Reply::withToolCall(GetRecordTool::NAME, ['address' => "people/{$adam->customerId}"], id: "call_{$call}"),
        range(1, $limit),
    ));
    runDrawerSearch($scene->company->id, $id);

    $search = loadDrawerSearch($scene->company->id, $id);

    expect($limit)->toBe(12)
        ->and($model->remaining())->toBe(0)
        ->and($search->state)->toBe(DrawerSearchState::Failed)
        ->and($search->answer)->toEqual(['sentence' => 'Teď jsem to nedohledala, zkus to říct jinak.', 'records' => []])
        ->and(Turns::all($scene->company)[0]->state)->toBe('done')
        ->and(Turns::handoffs($scene->company))->toBe([])
        ->and(conversationEntries($scene->company->id))->toBe(0)
        // Otázka je vyřízená: další tah nad stejným hledáním nevznikne.
        ->and(runDrawerSearch($scene->company->id, $id))->toBeFalse()
        ->and(Turns::all($scene->company))->toHaveCount(1);
});

it('tah ukončený poslední pojistkou hledání nenechá viset: čtení ho dorovná větou zálohy, bez předání', function () {
    ['scene' => $scene] = RecordTools::scene();
    $company = $scene->company->id;
    $id = drawerSearch($company, $scene->workerId, 'Kdy jsem byl u Nováka?');
    $mode = app(TurnModes::class)->of(AssistantMode::DrawerSearch);
    assert($mode instanceof DrawerSearchMode);
    FakeModel::swap([fn () => throw new RuntimeException('model spadl')]);

    // Dokud tah běží, hledání pořád hledá a čtení na něj nesahá.
    expect(fn () => runDrawerSearch($company, $id))->toThrow(TurnFailed::class);
    $running = CompanyContext::run($company, fn () => $mode->caughtUp(DrawerSearch::query()->findOrFail($id)));
    $turn = Turns::all($scene->company)[0];
    app(AssistantTurns::class)->lastResort($company, DrawerSearchTurnSubject::NAME, $id, AssistantMode::DrawerSearch, $turn->id, 1, FallbackReason::RetriesExhausted);
    $stuck = loadDrawerSearch($company, $id);
    $caughtUp = CompanyContext::run($company, fn () => $mode->caughtUp(DrawerSearch::query()->findOrFail($id)));

    expect($running->state)->toBe(DrawerSearchState::Searching)
        ->and($stuck->state)->toBe(DrawerSearchState::Searching)
        ->and(Turns::all($scene->company)[0]->state)->toBe('failed')
        ->and($caughtUp->state)->toBe(DrawerSearchState::Failed)
        ->and($caughtUp->answer)->toEqual(['sentence' => DrawerSearchMode::FALLBACK, 'records' => []])
        ->and(loadDrawerSearch($company, $id)->state)->toBe(DrawerSearchState::Failed)
        ->and(Turns::handoffs($scene->company))->toBe([]);
});

it('hledání, které už skončilo, pozdní zápis nepřepíše', function () {
    ['scene' => $scene] = RecordTools::scene();
    $company = $scene->company->id;
    $id = drawerSearch($company, $scene->workerId, 'Kdy jsem byl u Nováka?');
    FakeModel::swap([Reply::withText('Naposledy v září.')]);
    runDrawerSearch($company, $id);

    $late = app(Actions::class)->run($scene->assistantFor(), AdvanceDrawerSearch::settled($id, null, DrawerSearchState::Failed, DrawerSearchMode::FALLBACK));

    expect($late->data)->toBe(['state' => 'done'])
        ->and(loadDrawerSearch($company, $id)->answer['sentence'])->toBe('Naposledy v září.');
});

it('zrušené hledání: tah po nástroji skončí bez odpovědi a Bára se už neptá', function () {
    ['scene' => $scene] = RecordTools::scene();
    $id = drawerSearch($scene->company->id, $scene->workerId, 'Kdy jsem byl u Nováka?', extra: ['cancelled_at' => CarbonImmutable::now()]);

    $model = FakeModel::swap([Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Novák'], id: 'call_search'), Reply::withText('Naposledy v září.')]);
    runDrawerSearch($scene->company->id, $id);

    expect($model->remaining())->toBe(1)
        ->and(loadDrawerSearch($scene->company->id, $id)->answer)->toBeNull()
        ->and(Turns::handoffs($scene->company))->toBe([]);
});

it('stav hledání, který se nezapíše, tah neshodí', function () {
    ['scene' => $scene] = RecordTools::scene();
    $turn = new AssistantTurn((string) Str::uuid7(), $scene->company->id, AssistantMode::DrawerSearch, DrawerSearchTurnSubject::NAME, (string) Str::uuid7(), null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $stream = app(TurnModes::class)->of(AssistantMode::DrawerSearch)->stream($turn);

    $stream(new TextDelta('Kouknu se do lidí.'));
    $stream(new ToolCallStart('call_1', 1, SearchRecordsTool::NAME));

    expect(true)->toBeTrue();
});

it('hledání cizí firmy nikdo neuvidí: firma B ho nepřečte, tah nad ním nezačne a zápis ho nenajde', function () {
    ['scene' => $a] = RecordTools::scene();
    [$b] = RecordTools::otherCompany($a);
    $id = drawerSearch($a->company->id, $a->workerId, 'Kdy jsem byl u Nováka?');
    $model = FakeModel::swap([Reply::withText('Naposledy v září.')]);

    expect(loadDrawerSearch($b->company->id, $id))->toBeNull()
        ->and(runDrawerSearch($b->company->id, $id))->toBeFalse()
        ->and($model->remaining())->toBe(1)
        ->and(Turns::all($b->company))->toBe([])
        ->and(fn () => app(Actions::class)->run($b->assistantFor(), AdvanceDrawerSearch::settled($id, null, DrawerSearchState::Done, 'Cizí věta.')))->toThrow(ModelNotFoundException::class)
        ->and(loadDrawerSearch($a->company->id, $id)->answer)->toBeNull();
});

it('databáze sama odmítne hledání člověka, který ve firmě není', function () {
    ['scene' => $a] = RecordTools::scene();
    $stranger = Proposals::tradesman(Companies::create('Cizí firma'));

    expect(fn () => drawerSearch($a->company->id, $stranger, 'Kdy jsem byl u Nováka?'))->toThrow(QueryException::class);
});
