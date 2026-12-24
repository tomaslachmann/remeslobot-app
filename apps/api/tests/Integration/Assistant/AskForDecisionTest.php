<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Modes\AsksInAnswer;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\AskForDecision\InAnswer\QuestionInAnswer;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\GetTotal\GetTotalTool;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\EntryContent;
use App\Domain\Conversation\Kinds\QuestionCards;
use App\Domain\Conversation\Kinds\TextAssistant\QuickReplies;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnKey;
use App\Http\Resources\Conversation\ConversationEntryResource;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversations;
use Tests\Support\Drawer\SummedRecordKind;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Proposals;

/*
 * `ask_for_decision` (#715, #1816): v rozhovoru s řemeslníkem otázka kartu nezakládá. Je to konec odpovědi Báry a její
 * možnosti jsou rychlé odpovědi pod ní; další zprávou zmizí a ťuknutí je obyčejná zpráva (ADR 0049 zásada 8, jako
 * otázka v Claude Code). Kartou se ptá jen myšlení (Hlídač), kde v rozhovoru nikdo není: to drží `OneCardPerTopicTest`
 * a `WatcherOwnTextTest` (výsledek {@see AskForDecisionTool::ASKED} a karta). Tah zapisuje kroky vlastním spojením,
 * proto čistá databáze.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | otázka „buď, nebo“ s možnostmi | žádná karta; text odpovědi a za ním otázka, možnosti jako `quick_replies` v záznamu i API |
 * | model nic nedopíše, nebo otázku napíše i sám | odpověď je otázka; otázka v ní jednou |
 * | otevřená otázka | otázka v textu, bez možností |
 * | ťuknutí, jiná zpráva, soubor, další odpověď Báry | nabídka v API zmizí, v záznamu zůstane; ťuknutí je obyčejný `text_user` |
 * | zpráva kolegy v jeho rozhovoru | nabídku u mě neschová |
 * | druhá otázka v téže odpovědi | chyba pro model, platí první |
 * | možnosti mimo tvar rychlých odpovědí | chyba pro model, nic se nepoložilo |
 * | tah s kartou, odpověď nahrazená kontrolou | bez možností |
 * | tah se součtem peněz, který kontrolou projde | s možnostmi: jdou kontrolou s odpovědí (review #1892 S1) |
 * | obnovený tah | vlastní volání za druhou otázku nepovažuje |
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
});

const DECISION_QUESTION = 'Mám se mu omluvit a nabídnout jiný čas, nebo se ozveš sám?';

const DECISION_OPTIONS = ['Omluv se a nabídni jiný čas', 'Ozvu se mu sám'];

/** @param  list<string>  $options */
function decisionAsk(array $options = DECISION_OPTIONS, string $question = DECISION_QUESTION, string $id = 'call_ask'): Reply
{
    return Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => $question, ...($options === [] ? [] : ['options' => $options])], id: $id);
}

/** Řemeslník napíše, Bára zavolá `$calls` a odpoví `$answer`. */
function decisionTurn(Appointments $scene, string $answer, Reply ...$calls): FakeModel
{
    return TradesmanTurns::ask($scene, 'Novák zítra nestihne termín.', [...$calls, Reply::withText($answer)]);
}

/** @return list<Proposal> */
function decisionCards(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', '!=', 'notice')->get()->all());
}

/** @return array<string, mixed> poslední záznam rozhovoru, jak ho vrací API */
function decisionLastApi(Appointments $scene): array
{
    $entries = TradesmanTurns::api($scene);

    return end($entries);
}

it('otázka s možnostmi v rozhovoru: žádná karta, konec odpovědi a možnosti v záznamu i v API', function () {
    $model = decisionTurn($this->scene, 'Novák zítra nemůže.', decisionAsk());

    $tools = array_map(fn ($tool) => $tool->name, $model->prompts()[0]->tools);
    $entry = TradesmanTurns::entries($this->scene)[1];

    expect($tools)->toContain(AskForDecisionTool::NAME)->not->toContain(AskTradesmanTool::NAME)
        ->and(ReplyTurns::results($model)[0])->toBe([QuestionInAnswer::ASKED, false])
        ->and(decisionCards($this->scene))->toBe([])
        ->and($entry)->toBe([TextAssistantKind::NAME, ['text' => "Novák zítra nemůže.\n\n".DECISION_QUESTION, QuickReplies::FIELD => DECISION_OPTIONS, QuestionCards::FIELD => []]])
        ->and(decisionLastApi($this->scene))->toMatchArray(['kind' => 'text_assistant', 'text' => "Novák zítra nemůže.\n\n".DECISION_QUESTION, 'quick_replies' => DECISION_OPTIONS])
        ->and(TradesmanTurns::api($this->scene)[0])->not->toHaveKey('quick_replies');
});

it('model po otázce nic nenapíše, nebo ji napíše sám: odpověď je otázka, jednou, a model se znovu nevolá', function (string $answer) {
    $model = TradesmanTurns::ask($this->scene, 'Novák zítra nestihne termín.', [decisionAsk(), Reply::withText($answer), Reply::withText('Tohle se nezavolá.')]);

    expect($model->remaining())->toBe(1)
        ->and(decisionLastApi($this->scene))->toMatchArray(['text' => DECISION_QUESTION, 'quick_replies' => DECISION_OPTIONS])
        ->and(Turns::handoffs($this->scene->company))->toBe([]);
})->with(['nic' => [''], 'sama otázku' => [DECISION_QUESTION]]);

it('otevřená otázka je text odpovědi bez možností a bez karty', function () {
    decisionTurn($this->scene, 'Zákazník chce slevu.', decisionAsk([], 'Na kolik to vidíš?'));

    expect(decisionLastApi($this->scene))->toMatchArray(['text' => "Zákazník chce slevu.\n\nNa kolik to vidíš?"])->not->toHaveKey('quick_replies')
        ->and(TradesmanTurns::entries($this->scene)[1][1])->not->toHaveKey(QuickReplies::FIELD)
        ->and(decisionCards($this->scene))->toBe([]);
});

it('ťuknutí je obyčejná zpráva řemeslníka a nabídka po ní i po další odpovědi Báry zmizí; v záznamu zůstane', function () {
    decisionTurn($this->scene, 'Novák zítra nemůže.', decisionAsk());
    TradesmanTurns::ask($this->scene, DECISION_OPTIONS[1], [Reply::withText('Dobře, nechám to na tobě.')]);

    $entries = TradesmanTurns::api($this->scene);

    expect($entries[2])->toMatchArray(['kind' => 'text_user', 'text' => DECISION_OPTIONS[1]])
        ->and(TradesmanTurns::entries($this->scene)[2][1])->toBe(['text' => DECISION_OPTIONS[1]])
        ->and($entries[1])->not->toHaveKey('quick_replies')
        ->and(end($entries))->not->toHaveKey('quick_replies')
        ->and(TradesmanTurns::entries($this->scene)[1][1][QuickReplies::FIELD])->toBe(DECISION_OPTIONS);
});

it('soubor od řemeslníka nabídku schová; zpráva kolegy v jeho vlastním rozhovoru ne', function () {
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    Queue::fake([ScanFileObject::class]);
    decisionTurn($this->scene, 'Novák zítra nemůže.', decisionAsk());
    $colleague = Proposals::tradesman($this->scene->company);
    Conversations::append(Actor::tradesman($this->scene->company->id, $colleague), $colleague, 'text_user', ['text' => 'Ahoj.']);

    expect(decisionLastApi($this->scene))->toHaveKey('quick_replies');

    $file = app(Files::class)->storeTrusted(Actor::system($this->scene->company->id), FileFixtures::stream(FileFixtures::png('fotka')), 'company', $this->scene->company->id, 'conversation_file');
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'file_user', ['file_id' => $file]);

    expect(TradesmanTurns::api($this->scene)[1])->not->toHaveKey('quick_replies');
});

it('stránka záznamů zjistí, kde nabídka platí, jedním dotazem: možnosti má jen poslední odpověď', function () {
    decisionTurn($this->scene, 'Novák zítra nemůže.', decisionAsk());
    TradesmanTurns::ask($this->scene, 'A Dvořák?', [decisionAsk(['Zavolám mu', 'Napiš mu ty'], 'Zavoláš mu, nebo mu mám napsat?'), Reply::withText('Dvořák taky ne.')]);

    DB::enableQueryLog();
    $page = UserContext::run($this->scene->workerId, fn () => CompanyContext::run($this->scene->company->id, fn () => ConversationEntryResource::collection(ConversationEntry::query()->orderBy('seq')->get())->resolve(request())));
    $lookups = array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'max(seq)'));

    expect(array_map(fn (array $entry) => $entry['quick_replies'] ?? null, $page))->toBe([null, null, null, ['Zavolám mu', 'Napiš mu ty']])
        ->and($lookups)->toHaveCount(1);
});

it('druhá otázka v téže odpovědi se nepoloží a model se to dozví; platí první', function () {
    $model = decisionTurn($this->scene, 'Novák zítra nemůže.', decisionAsk(), decisionAsk(['Ano', 'Ne'], 'Mám mu to napsat hned?', 'call_again'));

    expect(array_column(ReplyTurns::results($model), 1))->toBe([false, true])
        ->and(ReplyTurns::results($model)[1][0])->toStartWith(QuestionInAnswer::ONE_PER_ANSWER)
        ->and(decisionLastApi($this->scene))->toMatchArray(['text' => "Novák zítra nemůže.\n\n".DECISION_QUESTION, 'quick_replies' => DECISION_OPTIONS]);
});

it('dvě otázky v jedné odpovědi modelu (jedno kolo, dva nástroje): první se položí, druhá dostane chybu', function () {
    $both = new Reply([
        new ToolCall('call_first', AskForDecisionTool::NAME, json_encode(['topic_kind' => 'other', 'question' => DECISION_QUESTION, 'options' => DECISION_OPTIONS], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
        new ToolCall('call_second', AskForDecisionTool::NAME, json_encode(['topic_kind' => 'other', 'question' => 'Mám mu to napsat hned?', 'options' => ['Ano', 'Ne']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
    ], StopReason::ToolCall);
    $model = decisionTurn($this->scene, 'Novák zítra nemůže.', $both);

    expect(ReplyTurns::results($model)[0])->toBe([QuestionInAnswer::ASKED, false])
        ->and(ReplyTurns::results($model)[1][0])->toStartWith(QuestionInAnswer::ONE_PER_ANSWER)
        ->and(ReplyTurns::results($model)[1][1])->toBeTrue()
        ->and(decisionLastApi($this->scene))->toMatchArray(['text' => "Novák zítra nemůže.\n\n".DECISION_QUESTION, 'quick_replies' => DECISION_OPTIONS]);
});

it('možnosti, které jako rychlé odpovědi neprojdou, model dostane jako chybu a otázka se nepoloží', function (array $options) {
    $model = decisionTurn($this->scene, 'Novák zítra nemůže.', decisionAsk($options));

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(QuestionInAnswer::OPTIONS, QuickReplies::MIN, QuickReplies::MAX, QuickReplies::MAX_LENGTH), true])
        ->and(decisionLastApi($this->scene))->toMatchArray(['text' => 'Novák zítra nemůže.'])->not->toHaveKey('quick_replies')
        ->and(decisionCards($this->scene))->toBe([]);
})->with([
    'jedna' => [['Jen jedna']],
    'pět' => [['a', 'b', 'c', 'd', 'e']],
    'dlouhá' => [['Ano', str_repeat('x', QuickReplies::MAX_LENGTH + 1)]],
    'prázdná' => [['Ano', ' ']],
    'stejné' => [['Ano', 'Ano']],
]);

it('tah, který jednal kartou, otázku řekne bez možností: ťuknuté „Ano“ by šlo vzít za odpověď na kartu', function () {
    $rule = Reply::withToolCall(ProposeRuleTool::NAME, ['kind' => 'free', 'sentence' => 'Ráno nevolej.', 'scope' => 'company', 'about_price_or_discount' => false], id: 'call_rule');
    decisionTurn($this->scene, 'Dohodu máš na kartě.', $rule, decisionAsk(['Ano', 'Ne'], 'Platí to i pro Nováka?'));

    expect(decisionLastApi($this->scene))->toMatchArray(['text' => "Dohodu máš na kartě.\n\nPlatí to i pro Nováka?"])->not->toHaveKey('quick_replies');
});

it('tah, který sečetl peníze: otázka jde kontrolou i s možnostmi; prošlá odpověď je má, nahrazená otázku i možnosti ztratí', function (array $checks, string $text, ?array $replies) {
    ['scene' => $scene] = RecordTools::scene();
    SummedRecordKind::register(['Adam Novák' => 'payer-net', 'Bedřich Novák' => 'cash']);
    app()->forgetInstance(TurnTools::class);
    TradesmanTurns::install();
    TradesmanTurns::scriptedChecks();
    $total = Reply::withToolCall(GetTotalTool::NAME, ['kind' => SummedRecordKind::NAME, 'measure' => SummedRecordKind::OWED], id: 'call_total');

    $model = TradesmanTurns::ask($scene, 'Kolik mi lidi dluží?', [$total, decisionAsk(['Pošli upomínky', 'Zatím nic'], 'Mám poslat upomínky?'), ...$checks]);
    $checked = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === ConversationAnswerCheck::NAME));

    expect(ReplyTurns::firstMessage($checked[0]))->toContain(trim(json_encode("Mám poslat upomínky?\n– Pošli upomínky\n– Zatím nic", JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), '"'))
        ->and(decisionLastApi($scene))->toMatchArray(['text' => $text])
        ->and(decisionLastApi($scene)['quick_replies'] ?? null)->toBe($replies);
})->with([
    'projde' => [[Reply::withText('Lidi ti něco dluží.'), ReplyTurns::checkPasses()], "Lidi ti něco dluží.\n\nMám poslat upomínky?", ['Pošli upomínky', 'Zatím nic']],
    'nahrazená' => [[Reply::withText('Dluží ti 12 400 Kč.'), ReplyTurns::checkFinds('12 400 Kč'), Reply::withText('Dluží ti 12 500 Kč.'), ReplyTurns::checkFinds('12 500 Kč')], 'Tu částku ti teď s jistotou neřeknu, zkus se zeptat jinak.', null],
]);

it('obnovený tah: vlastní volání pod týmž klíčem za druhou otázku nepovažuje', function () {
    decisionTurn($this->scene, 'Novák zítra nemůže.', decisionAsk());
    $turn = Turns::all($this->scene->company)[0];
    $record = CompanyContext::run($this->scene->company->id, fn () => TurnRecord::query()->findOrFail($turn->id))->turn();
    $call = new ToolCall('call_ask', AskForDecisionTool::NAME, json_encode(['topic_kind' => 'other', 'question' => DECISION_QUESTION, 'options' => DECISION_OPTIONS], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    $run = fn (int $index) => new ToolRun($record, TurnKey::call($record->id, 1, $index), Actor::assistantFor($this->scene->company->id, $this->scene->workerId)->under(VerdictCeiling::explicit()));

    expect(app(QuestionInAnswer::class)->ask($call, $run(0))->text)->toBe(QuestionInAnswer::ASKED)
        ->and(app(QuestionInAnswer::class)->ask($call, $run(1))->text)->toBe(QuestionInAnswer::ONE_PER_ANSWER);
});

it('v rozhovoru se ptá řemeslník, v myšlení nikdo: kartou se ptá jen režim bez rozhraní AsksInAnswer', function () {
    $modes = app(TurnModes::class);

    expect($modes->of(AssistantMode::Tradesman))->toBeInstanceOf(AsksInAnswer::class)
        ->and($modes->of(AssistantMode::Watcher))->not->toBeInstanceOf(AsksInAnswer::class)
        ->and(app(TurnTools::class)->get(AskForDecisionTool::NAME)->modes())->toBe([AssistantMode::Tradesman, AssistantMode::Watcher]);
});

it('nástroj nemluví o zákazníkovi, nemá odkazy na čekající otázky a neposílá dotazy mimo nástroj', function () {
    $definition = app(TurnTools::class)->get(AskForDecisionTool::NAME)->definition();
    $schema = json_decode($definition->parametersSchema, true, flags: JSON_THROW_ON_ERROR);
    $text = mb_strtolower($definition->description.$definition->parametersSchema);

    expect(array_keys($schema['properties']))->toBe(['question', 'options', 'topic_kind', 'proposal_ids'])
        ->and($schema['required'])->toBe(['question', 'topic_kind'])
        ->and($text)->not->toContain('zákazn')
        ->and($text)->not->toContain('replaces')
        ->and($text)->not->toContain('waiting_for')
        ->and($definition->description)->not->toContain('rovnou do odpovědi');
});

it('tvar rychlých odpovědí hlídá záznam i sdílené pravidlo', function (array $body, bool $valid) {
    $check = fn () => (new TextAssistantKind)->validate(new EntryContent($body));

    $valid ? expect($check)->not->toThrow(Rejection::class) : expect($check)->toThrow(Rejection::class);
})->with([
    'dvě' => [['text' => 'Otázka?', QuickReplies::FIELD => ['Ano', 'Ne']], true],
    'čtyři' => [['text' => 'Otázka?', QuickReplies::FIELD => ['a', 'b', 'c', 'd']], true],
    'jedna' => [['text' => 'Otázka?', QuickReplies::FIELD => ['Ano']], false],
    'pět' => [['text' => 'Otázka?', QuickReplies::FIELD => ['a', 'b', 'c', 'd', 'e']], false],
    'dlouhá' => [['text' => 'Otázka?', QuickReplies::FIELD => ['Ano', str_repeat('x', QuickReplies::MAX_LENGTH + 1)]], false],
    'nejdelší' => [['text' => 'Otázka?', QuickReplies::FIELD => ['Ano', str_repeat('x', QuickReplies::MAX_LENGTH)]], true],
    'ne seznam' => [['text' => 'Otázka?', QuickReplies::FIELD => 'Ano'], false],
    'objekt' => [['text' => 'Otázka?', QuickReplies::FIELD => ['a' => 'Ano', 'b' => 'Ne']], false],
]);
