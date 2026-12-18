<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\AskForDecision\InAnswer\QuestionInAnswer;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Conversation\Kinds\TextAssistant\QuickReplies;
use Tests\Support\Appointments;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Drawer\SummedRecordKind;
use Tests\TestCase;

/*
 * Konec tahu po výtce kontroly částek (#1717, varianta A2): co tah zapíše, odpovídá tomu, co doopravdy odešlo.
 * Přemýšlení kontrolou nejde: tah, který vrátil odpověď k přepsání, ho nepřikládá (stejně jako tah se součtem peněz),
 * a záloha také ne. Otázka v odpovědi (`ask_for_decision`), položená i odmítnutá, se do paměti nástrojů neukládá;
 * co z ní odešlo, nese záznam odpovědi v historii.
 * Kontrola běží díky paměti nástrojů z první zprávy (výpis dlužníků).
 *
 * | Situace | Záznam odpovědi | Další tah: historie | Další tah: paměť nástrojů |
 * |---|---|---|---|
 * | kontrola odmítne oba pokusy s otázkou (i s chybnou otázkou) | náhradní věta bez přemýšlení a bez tlačítek | náhradní věta bez přemýšlení | bez `ask_for_decision` (ani chybné), výpis dlužníků ano |
 * | druhý pokus po výtce projde | otázka s tlačítky, bez přemýšlení | text s otázkou a tlačítka, bez přemýšlení | bez `ask_for_decision` |
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

/** Scéna s dlužníky a první zpráva s výpisem: do dalších tahů ho přehraje paměť nástrojů, takže kontrola částek běží. */
function turnEndScene(TestCase $test): Appointments
{
    ['scene' => $scene] = RecordTools::scene();
    SummedRecordKind::register(['Adam Novák' => 'payer-net', 'Bedřich Novák' => 'cash']);
    app()->forgetInstance(TurnTools::class);
    TradesmanTurns::install();
    TradesmanTurns::scriptedChecks();
    TimeTravel::to($test, '2026-09-01 10:00');
    TradesmanTurns::ask($scene, 'Kdo mi dluží?', [Reply::withToolCall(ListRecordsTool::NAME, ['kind' => SummedRecordKind::NAME], id: 'call_list'), Reply::withText('Dluží ti Adam a Bedřich.'), ReplyTurns::checkPasses()]);
    Turns::drainEvents();
    TimeTravel::to($test, '2026-09-01 10:04');

    return $scene;
}

function turnEndAsk(string $question, string $thinking, string $id): Reply
{
    return Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => $question, 'options' => ['Pošli', 'Zatím ne']], text: $thinking, id: $id);
}

/**
 * Další tah po tahu z testu: systémový prompt jeho prvního volání.
 */
function turnEndNext(TestCase $test, Appointments $scene): string
{
    TimeTravel::to($test, '2026-09-01 10:08');
    app(FakeModel::class)->answering(ConversationAnswerCheck::NAME, ReplyTurns::checkPasses());
    $model = TradesmanTurns::ask($scene, 'A Bedřich?', [Reply::withText('Bedřich taky.')]);
    $turns = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));

    return $turns[0]->system;
}

/** Poslední odpověď Báry v historii dalšího tahu. */
function turnEndAnswerInHistory(string $system): array
{
    $answers = array_values(array_filter(TradesmanTurns::subject($system)['conversation']['history'], fn (array $entry) => $entry['author'] === 'assistant'));

    return end($answers);
}

/** Blok paměti nástrojů v systémovém promptu dalšího tahu. */
function turnEndMemory(string $system): string
{
    $at = strpos($system, ToolMemoryBlock::HEADER);
    expect($at)->not->toBeFalse();

    return substr($system, (int) $at);
}

/** @return array<string, mixed> */
function turnEndLast(Appointments $scene): array
{
    $entries = TradesmanTurns::api($scene);

    return end($entries);
}

it('kontrola odmítne oba pokusy s otázkou: záznam ani další tah nenesou přemýšlení ani otázku odmítnutých pokusů', function () {
    $scene = turnEndScene($this);
    $model = TradesmanTurns::ask($scene, 'Co s Adamem?', [
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Poslat upomínku na 15 100 Kč?', 'options' => ['Jen jedna']], id: 'call_bad'),
        turnEndAsk('Mám Adamovi poslat upomínku na 15 100 Kč?', 'Částka v nabídce nesedí, mělo to být 15 100 Kč.', 'call_first'),
        Reply::withText('Adam ti dluží 15 100 Kč.'),
        ReplyTurns::checkFinds('15 100 Kč'),
        turnEndAsk('Mám Adamovi poslat upomínku na 15 000 Kč?', 'Tak tedy 15 000 Kč.', 'call_again'),
        Reply::withText('Adam ti dluží 15 000 Kč.'),
        ReplyTurns::checkFinds('15 000 Kč'),
    ]);

    expect($model->remaining())->toBe(0)
        ->and(array_column(ReplyTurns::results($model), 1))->toBe([true, false, false])
        ->and(turnEndLast($scene))->toMatchArray(['text' => 'Tu částku ti teď s jistotou neřeknu, zkus se zeptat jinak.', 'thinking' => null])
        ->not->toHaveKey(QuickReplies::FIELD);

    $system = turnEndNext($this, $scene);
    $memory = turnEndMemory($system);

    expect(turnEndAnswerInHistory($system))->toMatchArray(['text' => 'Tu částku ti teď s jistotou neřeknu, zkus se zeptat jinak.'])
        ->not->toHaveKey('thinking')
        ->not->toHaveKey(QuickReplies::FIELD)
        ->and($memory)->toContain('] '.ListRecordsTool::NAME.' ')
        ->not->toContain('] '.AskForDecisionTool::NAME.' ')
        ->not->toContain(QuestionInAnswer::ASKED)
        ->not->toContain('Poslat upomínku na 15 100 Kč?');
});

it('druhý pokus po výtce projde: přemýšlení se nepřiloží, otázku nese záznam odpovědi a paměť nástrojů ji nemá', function () {
    $scene = turnEndScene($this);
    TradesmanTurns::ask($scene, 'Co s Adamem?', [
        turnEndAsk('Mám Adamovi poslat upomínku na 15 100 Kč?', 'Částka v nabídce nesedí, mělo to být 15 100 Kč.', 'call_first'),
        Reply::withText('Adam ti dluží 15 100 Kč.'),
        ReplyTurns::checkFinds('15 100 Kč'),
        turnEndAsk('Mám Adamovi poslat upomínku?', 'Částku vynechám, zeptám se jen na upomínku.', 'call_again'),
        Reply::withText('Adam ti pořád dluží.'),
        ReplyTurns::checkPasses(),
    ]);

    expect(turnEndLast($scene))->toMatchArray(['text' => "Adam ti pořád dluží.\n\nMám Adamovi poslat upomínku?", QuickReplies::FIELD => ['Pošli', 'Zatím ne']])
        ->and(turnEndLast($scene)['thinking'])->toBeNull();

    $system = turnEndNext($this, $scene);

    expect(turnEndAnswerInHistory($system))->toMatchArray([
        'text' => "Adam ti pořád dluží.\n\nMám Adamovi poslat upomínku?",
        QuickReplies::FIELD => ['Pošli', 'Zatím ne'],
    ])
        ->not->toHaveKey('thinking')
        ->and(turnEndMemory($system))->not->toContain('] '.AskForDecisionTool::NAME.' ');
});
