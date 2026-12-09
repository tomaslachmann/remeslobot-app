<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Text;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\Tools\FreeTime\FreeTimeTool;
use App\Domain\Assistant\Tools\GetTotal\GetTotalTool;
use App\Domain\Assistant\Tools\OfferQuickReplies\OfferQuickRepliesTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Drawer\Records\RecordKinds;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversation\RecordingStream;
use Tests\Support\Drawer\SummedRecordKind;

/*
 * Součty peněz v rozhovoru (#923, zakladatel 9. 11. 2026: „I v rozhovoru“, „Finance jen majitel“;
 * tabulka testů z #846 schválená 9. 11. 2026): odpověď tahu, který sečetl peníze, jde řemeslníkovi
 * až po kontrole částek, ne proudem, a bez přemýšlení (manažer k #923, varianta a); při nálezu má
 * Bára jeden další pokus, pak dostane řemeslník větu bez částky. Nad testovacím druhem s mírou, skutečné druhy ji dostanou v #850.
 * Od #1717 jsou oporou výsledky nástrojů tahu (i `get_total` s phrase) a slova řemeslníka.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

/** Řemeslník, který je vlastník, a zákazníci scény, kteří dluží; nástroje i režim už vidí druh s mírou. */
function conversationTotalsScene(): Appointments
{
    ['scene' => $scene] = RecordTools::scene();
    SummedRecordKind::register(['Adam Novák' => 'payer-net', 'Bedřich Novák' => 'cash']);
    app()->forgetInstance(TurnTools::class);
    TradesmanTurns::install();
    TradesmanTurns::scriptedChecks();

    return $scene;
}

function conversationTotalCall(string $text = ''): Reply
{
    return Reply::withToolCall(GetTotalTool::NAME, ['kind' => SummedRecordKind::NAME, 'measure' => SummedRecordKind::OWED], id: 'call_total', text: $text);
}

/** Kolik lidé dluží, jak to řekne kód. */
function conversationOwed(Appointments $scene): string
{
    $total = CompanyContext::run($scene->company->id, fn () => app(RecordKinds::class)->total(SummedRecordKind::NAME, SummedRecordKind::OWED, [], Actor::assistantFor($scene->company->id, $scene->workerId)));

    return SpokenAmount::of($total->value, $total->currency);
}

/** @return list<Prompt> */
function conversationChecks(FakeModel $model): array
{
    return array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === ConversationAnswerCheck::NAME));
}

/** @return array<string, mixed> */
function conversationCheckSubject(Prompt $check): array
{
    $message = ReplyTurns::firstMessage($check);

    return json_decode(substr($message, (int) strpos($message, "\n") + 1), true, 16, JSON_THROW_ON_ERROR);
}

/** @return list<array<string, mixed>> */
function conversationAnswers(Appointments $scene): array
{
    return array_values(array_map(fn (array $entry) => $entry[1], array_filter(TradesmanTurns::entries($scene), fn (array $entry) => $entry[0] === TextAssistantKind::NAME)));
}

it('částka z get_total, která sedí, odejde řemeslníkovi po kontrole jako záznam rozhovoru, ne proudem, a bez přemýšlení', function () {
    $scene = conversationTotalsScene();
    $owed = conversationOwed($scene);
    $model = TradesmanTurns::ask($scene, 'Kolik mi lidi dluží?', [
        conversationTotalCall('Sečtu to.'),
        Reply::withText("Lidi ti dluží {$owed}."),
        ReplyTurns::checkPasses(),
    ]);

    [$check] = conversationChecks($model);
    $subject = conversationCheckSubject($check);

    expect($model->remaining())->toBe(0)
        ->and(array_keys($subject))->toBe(['text', 'today', 'results', 'tradesman_said', 'tradesman_earlier', 'standing_memory'])
        ->and($subject['text'])->toBe("Lidi ti dluží {$owed}.")
        ->and($subject['today'])->toBe('2026-11-09')
        ->and(array_column($subject['results'], 'tool'))->toBe([GetTotalTool::NAME])
        ->and($subject['results'][0]['input'])->toBe(['kind' => SummedRecordKind::NAME, 'measure' => SummedRecordKind::OWED])
        ->and($subject['results'][0]['result'])->toContain($owed)
        ->and(json_encode($subject['tradesman_said'], JSON_UNESCAPED_UNICODE))->toContain('Kolik mi lidi dluží?')
        ->and(conversationAnswers($scene))->toBe([['text' => "Lidi ti dluží {$owed}."]])
        ->and(RecordingStream::streamedText())->toBe('')
        ->and(RecordingStream::messages())->toBe(['done:tool_call', 'done:end_turn']);
});

it('tah, který sečetl peníze, rychlé odpovědi nenese (#1816): mohla by v nich být částka mimo kontrolu', function () {
    $scene = conversationTotalsScene();
    $owed = conversationOwed($scene);
    TradesmanTurns::ask($scene, 'Kolik mi lidi dluží?', [
        Reply::withToolCall(OfferQuickRepliesTool::NAME, ['replies' => ['Pošli upomínky', 'Zatím nic']]),
        conversationTotalCall(),
        Reply::withText("Lidi ti dluží {$owed}. Mám poslat upomínky?"),
        ReplyTurns::checkPasses(),
    ]);

    expect(conversationAnswers($scene))->toBe([['text' => "Lidi ti dluží {$owed}. Mám poslat upomínky?"]]);
});

it('odhad částky v přemýšlení se správnou odpovědí projde bez dalšího pokusu: přemýšlení se nekontroluje ani nedoručí', function () {
    $scene = conversationTotalsScene();
    $owed = conversationOwed($scene);
    $model = TradesmanTurns::ask($scene, 'Kolik mi lidi dluží?', [
        conversationTotalCall('Odhadem 9 000 Kč, ověřím to.'),
        Reply::withText("Lidi ti dluží {$owed}."),
        ReplyTurns::checkPasses(),
    ]);

    expect($model->remaining())->toBe(0)
        ->and(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN))->toHaveCount(2)
        ->and(conversationChecks($model))->toHaveCount(1)
        ->and(json_encode(conversationCheckSubject(conversationChecks($model)[0]), JSON_UNESCAPED_UNICODE))->not->toContain('9 000')
        ->and(conversationAnswers($scene))->toBe([['text' => "Lidi ti dluží {$owed}."]])
        ->and(RecordingStream::messages())->toBe(['done:tool_call', 'done:end_turn']);
});

it('výsledek get_total nese částku tak, jak ji kód řekne, a součet od vlastníka', function () {
    $scene = conversationTotalsScene();
    $model = TradesmanTurns::ask($scene, 'Kolik mi lidi dluží?', [conversationTotalCall(), Reply::withText('Hotovo.'), ReplyTurns::checkPasses()]);

    $result = $model->prompts()[1]->messages[2]->content[0];
    $body = json_decode(explode("\n\nV tomto tahu", $result->content)[0], true, 8, JSON_THROW_ON_ERROR)['body'];

    expect($result->isError)->toBeFalse()
        ->and($body['phrase'])->toBe(conversationOwed($scene))
        ->and($body['count'])->toBe(2);
});

it('částka, která v get_total není, neprojde: Bára dostane výtku a další pokus, opravená odpověď odejde', function () {
    $scene = conversationTotalsScene();
    $owed = conversationOwed($scene);
    $model = TradesmanTurns::ask($scene, 'Kolik mi lidi dluží?', [
        conversationTotalCall(),
        Reply::withText('Lidi ti dluží 12 400 Kč.'),
        ReplyTurns::checkFinds('12 400 Kč'),
        Reply::withText("Lidi ti dluží {$owed}."),
        ReplyTurns::checkPasses(),
    ]);

    $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));
    $rebuke = array_last($turn[2]->messages)->content[0];

    expect($turn)->toHaveCount(3)
        ->and($rebuke)->toBeInstanceOf(Text::class)
        ->and($rebuke->text)->toContain('12 400 Kč')->toContain('phrase')
        ->and(conversationChecks($model))->toHaveCount(2)
        ->and(array_column(conversationAnswers($scene), 'text'))->toBe(["Lidi ti dluží {$owed}."])
        ->and(RecordingStream::streamedText())->toBe('')
        ->and(Turns::all($scene->company)[0]->state)->toBe('done');
});

it('po druhém nálezu dostane řemeslník větu bez částky a bez přemýšlení', function () {
    $scene = conversationTotalsScene();
    $model = TradesmanTurns::ask($scene, 'Kolik mi lidi dluží?', [
        conversationTotalCall('Sečtu to, máš tam asi 9 000 Kč.'),
        Reply::withText('Lidi ti dluží 12 400 Kč.'),
        ReplyTurns::checkFinds('12 400 Kč'),
        Reply::withText('Lidi ti dluží 12 500 Kč.'),
        ReplyTurns::checkFinds('12 500 Kč', '9 000 Kč'),
        Reply::withText('Tohle už nikdo nečte.'),
    ]);

    expect($model->remaining())->toBe(1)
        ->and(conversationChecks($model))->toHaveCount(2)
        ->and(conversationAnswers($scene))->toBe([['text' => 'Tu částku ti teď s jistotou neřeknu, zkus se zeptat jinak.']])
        ->and(RecordingStream::streamedText())->toBe('')
        ->and(Turns::all($scene->company)[0]->state)->toBe('done');
});

it('tah bez součtu kontrolu neplatí a odpověď jde proudem jako dosud', function () {
    $scene = conversationTotalsScene();
    $model = TradesmanTurns::ask($scene, 'Ahoj, jak se máš?', [Reply::withText('Dobře, co potřebuješ?')]);

    expect(conversationChecks($model))->toBe([])
        ->and(RecordingStream::streamedText())->toBe('Dobře, co potřebuješ?')
        ->and(array_column(conversationAnswers($scene), 'text'))->toBe(['Dobře, co potřebuješ?']);
});

it('člen bez role vlastníka součet nedostane: nástroj vrátí odmítnutí z registru, nic se nenačte a kontrola neběží', function () {
    $scene = conversationTotalsScene();
    $member = Companies::user();
    Companies::addMember($scene->company, $member, 'member');
    $asker = new Appointments($scene->company, $member->id, $scene->customerId, $scene->jobId);
    SummedRecordKind::$sourced = 0;

    $model = TradesmanTurns::ask($asker, 'Kolik mi lidi dluží?', [conversationTotalCall(), Reply::withText('Finance vidí jen vlastník.')]);

    $result = $model->prompts()[1]->messages[2]->content[0];

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toStartWith('Finance vidí jen vlastník firmy, nic se nespočítalo.')
        ->and(SummedRecordKind::$sourced)->toBe(0)
        ->and(conversationChecks($model))->toBe([])
        ->and(array_column(conversationAnswers($asker), 'text'))->toBe(['Finance vidí jen vlastník.']);
});

it('tah, který sečetl peníze a skončil blokem bez textu, nepřiloží k bloku přemýšlení, které kontrolou neprošlo', function () {
    $scene = conversationTotalsScene();
    $model = TradesmanTurns::ask($scene, 'Kolik mi lidi dluží a kdy mám zítra volno?', [
        conversationTotalCall('Sečtu to.'),
        Reply::withToolCall(FreeTimeTool::NAME, ['from' => '2026-11-10', 'to' => '2026-11-10'], text: 'Dluží ti 9 000 Kč, kouknu i do kalendáře.'),
        Reply::withText(''),
    ]);

    expect(TradesmanTurns::lastBlock($scene))->toBeArray()
        ->and(TradesmanTurns::lastBlock($scene)['thinking'] ?? null)->toBeNull()
        ->and(conversationChecks($model))->toBe([])
        ->and(RecordingStream::messages())->toBe(['done:tool_call', 'done:tool_call', 'done:end_turn']);
});

it('odmítnuté get_total v tahu součet nedá, kontrola na něm nespadne a částka z úspěšného volání projde', function () {
    $scene = conversationTotalsScene();
    $owed = conversationOwed($scene);
    $model = TradesmanTurns::ask($scene, 'Kolik mi lidi dluží a kolik jsem vybral?', [
        conversationTotalCall(),
        Reply::withToolCall(GetTotalTool::NAME, ['kind' => SummedRecordKind::NAME, 'measure' => 'neexistuje'], id: 'call_rejected'),
        Reply::withText("Lidi ti dluží {$owed}."),
        ReplyTurns::checkPasses(),
    ]);

    $rejected = $model->prompts()[2]->messages[4]->content[0];
    [$check] = conversationChecks($model);

    expect($model->remaining())->toBe(0)
        ->and($rejected->isError)->toBeTrue()
        ->and(conversationChecks($model))->toHaveCount(1)
        ->and(array_column(conversationCheckSubject($check)['results'], 'input'))->toBe([['kind' => SummedRecordKind::NAME, 'measure' => SummedRecordKind::OWED]])
        ->and(conversationAnswers($scene))->toBe([['text' => "Lidi ti dluží {$owed}."]]);
});

it('po dvou odpovědích vrácených kvůli latince projde odpověď se součtem kontrolou a odejde s částkou, bez součtu odejde beze změny', function (bool $summed) {
    $scene = conversationTotalsScene();
    $owed = conversationOwed($scene);
    $answer = $summed ? "Lidi ti dluží {$owed}." : 'Dobře, co potřebuješ?';
    $model = TradesmanTurns::ask($scene, 'Kolik mi lidi dluží?', [
        ...($summed ? [conversationTotalCall()] : []),
        Reply::withText('Lidi ti dluží 你好.'),
        Reply::withText('Pořád 你好.'),
        Reply::withText($answer),
        ...($summed ? [ReplyTurns::checkPasses()] : []),
    ]);

    expect($model->remaining())->toBe(0)
        ->and(conversationChecks($model))->toHaveCount($summed ? 1 : 0)
        ->and(array_column(conversationAnswers($scene), 'text'))->toBe([$answer]);
})->with(['se součtem' => [true], 'bez součtu' => [false]]);
