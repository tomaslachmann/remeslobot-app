<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\ClaimChecks\Reads\MeasuredReads;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Internal\TurnRestore;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Drawer\Records\Payments\PaymentsRecordKind;
use App\Domain\Drawer\Searches\DrawerSearchState;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\DrawerSearches;
use Tests\Support\Assistant\DrawerTotals;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Drawer\SummedRecordKind;

/*
 * Kontrola věty po přečtení záznamu s penězi (#850, poznámka z review #958): tah, který přečetl záznam druhu, který se
 * sčítá (faktura), nebo druhu se značkou peněz (platba, dobropis; review #2092 S1), může částku zopakovat i bez `get_total`; věta proto jde přes kontrolu proti datům stejně jako po
 * součtu. Nad testovacím druhem s mírou; že se faktury sčítají, hlídá `InvoicesRecordKindTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | rozhovor: Bára přečte faktury a v odpovědi zopakuje částku | odpověď jde přes kontrolu, oporou je výsledek čtení |
 * | rozhovor: kontrola v částce najde nález | Bára dostane výtku a opravená odpověď odejde |
 * | rozhovor: Bára přečte platby (nesčítají se, ale nesou peníze) | odpověď jde přes kontrolu |
 * | rozhovor: Bára čte jen lidi | kontrola neběží |
 * | Šuplík: po přečtení faktur závěrečný text místo answer_search | do Šuplíku nejde, řemeslník dostane větu, ať to zkusí jinak |
 * | Šuplík: po přečtení faktur věta přes answer_search jen s lidmi pod ní | jde přes kontrolu |
 * | Šuplík: Bára čte jen lidi a odpoví závěrečným textem | projde jako dosud |
 * | krok tahu nejde obnovit | počítá se jako čtení s penězi: raději kontrola navíc, stejně jako rozhovor (review #2092 L5) |
 * | tah model ještě nevolal (stav hledání na začátku) | nic nepřečetl |
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

function measuredReadsConversation(): Appointments
{
    ['scene' => $scene] = RecordTools::scene();
    SummedRecordKind::register(['Adam Novák' => 'payer-net', 'Bedřich Novák' => 'cash']);
    app()->forgetInstance(TurnTools::class);
    TradesmanTurns::install();
    TradesmanTurns::scriptedChecks();

    return $scene;
}

function measuredReadsList(string $kind): Reply
{
    return Reply::withToolCall(ListRecordsTool::NAME, ['kind' => $kind], id: 'call_list');
}

function measuredReadsSearch(string $kind): Reply
{
    return Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => [$kind]], id: 'call_search');
}

/** @return list<Prompt> */
function measuredReadsChecks(FakeModel $model): array
{
    return array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === ConversationAnswerCheck::NAME));
}

/** @return list<string> */
function measuredReadsAnswers(Appointments $scene): array
{
    return array_values(array_map(fn (array $entry) => $entry[1]['text'], array_filter(TradesmanTurns::entries($scene), fn (array $entry) => $entry[0] === TextAssistantKind::NAME)));
}

it('rozhovor: odpověď s částkou po přečtení záznamů s penězi jde přes kontrolu a oporou je výsledek čtení', function () {
    $scene = measuredReadsConversation();
    $model = TradesmanTurns::ask($scene, 'Kolik mi dluží Adam?', [measuredReadsList(SummedRecordKind::NAME), Reply::withText('Adam ti dluží 12 100 Kč.'), ReplyTurns::checkPasses()]);

    [$check] = measuredReadsChecks($model);
    $message = ReplyTurns::firstMessage($check);
    $subject = json_decode(substr($message, (int) strpos($message, "\n") + 1), true, 16, JSON_THROW_ON_ERROR);

    expect($model->remaining())->toBe(0)
        ->and(array_column($subject['results'], 'tool'))->toBe([ListRecordsTool::NAME])
        ->and($subject['results'][0]['result'])->toContain('Adam Novák')
        ->and(measuredReadsAnswers($scene))->toBe(['Adam ti dluží 12 100 Kč.']);
});

it('rozhovor: částku, kterou kontrola nenajde v datech, Bára opraví a řemeslník dostane opravenou odpověď', function () {
    $scene = measuredReadsConversation();
    $model = TradesmanTurns::ask($scene, 'Kolik mi dluží Adam?', [
        measuredReadsList(SummedRecordKind::NAME),
        Reply::withText('Adam ti dluží 99 999 Kč.'),
        ReplyTurns::checkFinds('99 999 Kč'),
        Reply::withText('Adam ti dluží 12 100 Kč.'),
        ReplyTurns::checkPasses(),
    ]);

    expect($model->remaining())->toBe(0)
        ->and(measuredReadsChecks($model))->toHaveCount(2)
        ->and(measuredReadsAnswers($scene))->toBe(['Adam ti dluží 12 100 Kč.']);
});

it('rozhovor: odpověď po přečtení plateb jde přes kontrolu, i když se platby nesčítají (review #2092 S1)', function () {
    $scene = measuredReadsConversation();
    $invoice = DocumentDrafts::create($scene->company, job: DocumentDrafts::job($scene->company));
    $issued = CompanyActions::run($scene->company, new IssueDocumentContent($invoice, lumpSum: 237500));
    expect($issued->ok())->toBeTrue((string) $issued->reason);
    $paid = CompanyActions::run($scene->company, new RecordManualPayment($invoice, 100000), actor: Actor::tradesman($scene->company->id, $scene->workerId));
    expect($paid->ok())->toBeTrue((string) $paid->reason);

    $model = TradesmanTurns::ask($scene, 'Kolik mi zaplatil Adam?', [measuredReadsList(PaymentsRecordKind::NAME), Reply::withText('Adam ti zaplatil 1 000 Kč.'), ReplyTurns::checkPasses()]);

    expect($model->remaining())->toBe(0)
        ->and(measuredReadsChecks($model))->toHaveCount(1)
        ->and(measuredReadsAnswers($scene))->toBe(['Adam ti zaplatil 1 000 Kč.']);
});

it('rozhovor: tah, který četl jen lidi, kontrolu neplatí', function () {
    $scene = measuredReadsConversation();
    $model = TradesmanTurns::ask($scene, 'Koho mám v adresáři?', [measuredReadsList('people'), Reply::withText('Máš tam Adama a Bedřicha.')]);

    expect($model->remaining())->toBe(0)
        ->and(measuredReadsChecks($model))->toBe([])
        ->and(measuredReadsAnswers($scene))->toBe(['Máš tam Adama a Bedřicha.']);
});

it('Šuplík: závěrečný text po přečtení záznamů s penězi kontrolu neobejde a do Šuplíku nejde', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    $id = DrawerSearches::ask($scene, 'Kolik mi dluží Adam?');
    $model = FakeModel::swap([measuredReadsSearch(SummedRecordKind::NAME), Reply::withText('Adam ti dluží 12 100 Kč.')]);

    DrawerSearches::runTurn($scene);

    $search = DrawerSearches::of($scene, $id);

    expect($model->remaining())->toBe(0)
        ->and(DrawerTotals::checks($model))->toBe([])
        ->and($search->state)->toBe(DrawerSearchState::Failed)
        ->and($search->answer)->toEqual(['sentence' => DrawerSearches::FALLBACK, 'records' => []]);
});

it('Šuplík: věta po přečtení záznamů s penězi jde přes kontrolu, i když jsou pod ní jen lidé', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    $id = DrawerSearches::ask($scene, 'Kolik mi dluží Adam?');
    $adam = 'people/'.DrawerTotals::personId($scene, 'Adam Novák');
    $model = FakeModel::swap([measuredReadsSearch(SummedRecordKind::NAME), DrawerTotals::answer('Adam ti dluží 12 100 Kč.', [$adam]), ReplyTurns::checkPasses()]);

    DrawerSearches::runTurn($scene);

    expect($model->remaining())->toBe(0)
        ->and(DrawerTotals::checks($model))->toHaveCount(1)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Adam ti dluží 12 100 Kč.');
});

it('Šuplík: tah, který četl jen lidi, odpoví závěrečným textem jako dosud', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    $id = DrawerSearches::ask($scene, 'Kdo je Adam?');
    $model = FakeModel::swap([measuredReadsSearch('people'), Reply::withText('Adam Novák je tvůj zákazník.')]);

    DrawerSearches::runTurn($scene);

    $search = DrawerSearches::of($scene, $id);

    expect($model->remaining())->toBe(0)
        ->and($search->state)->toBe(DrawerSearchState::Done)
        ->and($search->answer['sentence'])->toBe('Adam Novák je tvůj zákazník.');
});

it('tah, jehož krok nejde obnovit, se počítá jako čtení s penězi (raději kontrola navíc); tah bez kroku nic nepřečetl (review #2092 L5)', function () {
    $scene = measuredReadsConversation();
    TradesmanTurns::ask($scene, 'Koho mám v adresáři?', [measuredReadsList('people'), Reply::withText('Máš tam Adama a Bedřicha.')]);
    $turn = CompanyContext::run($scene->company->id, fn () => TurnRecord::query()->where('mode', AssistantMode::Tradesman)->sole()->turn());
    $fresh = new AssistantTurn((string) Str::uuid7(), $scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());

    expect(app(MeasuredReads::class)->in(app(TurnRestore::class)->turn($turn)))->toBeFalse()
        ->and(app(MeasuredReads::class)->in(app(TurnRestore::class)->turn($fresh)))->toBeFalse();

    // Záznam volání mezitím zmizel (retence, výmaz): co tah přečetl, už nejde zjistit.
    DB::connection(Connections::RETENTION)->table('model_calls')->delete();

    expect(app(TurnRestore::class)->turn($turn)->prompt())->toBeNull()
        ->and(app(MeasuredReads::class)->in(app(TurnRestore::class)->turn($turn)))->toBeTrue();
});
