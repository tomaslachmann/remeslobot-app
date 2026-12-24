<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\Internal\ReturnedAnswer;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\AskForDecision\InAnswer\QuestionInAnswer;
use App\Domain\Assistant\Tools\FreeTime\FreeTimeTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\RecordAbsence\RecordAbsenceTool;
use App\Domain\Assistant\Tools\RecordCost\RecordCostTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\UnfinishedReply;
use App\Domain\Conversation\Kinds\TextAssistant\QuickReplies;
use App\Domain\Steps\StepChange;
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
 *
 * Vrácená odpověď (nález B2 živého ověření 18. 12.): nález kontroly vrací jen jmenované částky, takže výtka nese, že
 * se vrací jen jmenované a co Bára v tahu udělala, má říct znovu (`ReturnedAnswer::NAMED_ONLY`); tah se zápisem k ní
 * dostane kroky tohoto tahu z deníku (dřívější tahy ne), peníze ve tvaru k vyslovení. Výtka, která vrací celou odpověď
 * (useknutá), jde beze změny i v tahu se zápisem. Blok tahu s vrácenou odpovědí přemýšlení nedostane.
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

/** Zpráva, se kterou šla odpověď zpět Báře: poslední zpráva volání tahu `$at`. */
function turnEndRebuke(FakeModel $model, int $at): string
{
    $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));
    $rebuke = array_last($turn[$at]->messages)->content[0];
    expect($rebuke)->toBeInstanceOf(Text::class);

    return $rebuke->text;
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
        turnEndAsk('Mám mu rovnou zavolat kvůli 15 100 Kč?', '', 'call_second'),
        Reply::withText('Adam ti dluží 15 100 Kč.'),
        ReplyTurns::checkFinds('15 100 Kč'),
        turnEndAsk('Mám Adamovi poslat upomínku na 15 000 Kč?', 'Tak tedy 15 000 Kč.', 'call_again'),
        Reply::withText('Adam ti dluží 15 000 Kč.'),
        ReplyTurns::checkFinds('15 000 Kč'),
    ]);

    expect($model->remaining())->toBe(0)
        ->and(ReplyTurns::results($model))->toBe([
            [sprintf(QuestionInAnswer::OPTIONS, QuickReplies::MIN, QuickReplies::MAX, QuickReplies::MAX_LENGTH), true],
            [QuestionInAnswer::ASKED, false],
            [QuestionInAnswer::ONE_PER_ANSWER, true],
            [QuestionInAnswer::ASKED, false],
        ])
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
        ->not->toContain('Poslat upomínku na 15 100 Kč?')
        ->not->toContain('Mám mu rovnou zavolat kvůli 15 100 Kč?');
});

it('druhý pokus po výtce projde: přemýšlení se nepřiloží, otázku nese záznam odpovědi a paměť nástrojů ji nemá', function () {
    $scene = turnEndScene($this);
    $model = TradesmanTurns::ask($scene, 'Co s Adamem?', [
        turnEndAsk('Mám Adamovi poslat upomínku na 15 100 Kč?', 'Částka v nabídce nesedí, mělo to být 15 100 Kč.', 'call_first'),
        Reply::withText('Adam ti dluží 15 100 Kč.'),
        ReplyTurns::checkFinds('15 100 Kč'),
        turnEndAsk('Mám Adamovi poslat upomínku?', 'Částku vynechám, zeptám se jen na upomínku.', 'call_again'),
        Reply::withText('Adam ti pořád dluží.'),
        ReplyTurns::checkPasses(),
    ]);

    // Tah bez zápisu: výtka nese, co zůstává, kroky deníku ne.
    expect(turnEndRebuke($model, 2))->toEndWith(QuestionInAnswer::IN_REBUKE.' '.ReturnedAnswer::NAMED_ONLY)
        ->and(turnEndLast($scene))->toMatchArray(['text' => "Adam ti pořád dluží.\n\nMám Adamovi poslat upomínku?", QuickReplies::FIELD => ['Pošli', 'Zatím ne']])
        ->and(turnEndLast($scene)['thinking'])->toBeNull();

    $system = turnEndNext($this, $scene);

    expect(turnEndAnswerInHistory($system))->toMatchArray([
        'text' => "Adam ti pořád dluží.\n\nMám Adamovi poslat upomínku?",
        QuickReplies::FIELD => ['Pošli', 'Zatím ne'],
    ])
        ->not->toHaveKey('thinking')
        ->and(turnEndMemory($system))->not->toContain('] '.AskForDecisionTool::NAME.' ');
});

it('vrácená odpověď v tahu se zápisem nepřítomnosti: výtka řekne, co zůstává, a nese krok tahu z deníku', function () {
    $scene = turnEndScene($this);
    $model = TradesmanTurns::ask($scene, 'Jsem pryč od středy do pátku. Kolik mi dluží Adam?', [
        Reply::withToolCall(RecordAbsenceTool::NAME, ['appointments_decided' => false, 'customer_named' => false, 'first_day' => '2026-09-02', 'return_date' => '2026-09-05'], id: 'call_absence'),
        Reply::withText('Zapsala jsem, že jsi pryč od středy 2. do pátku 4. září. Adam ti dluží 15 100 Kč.'),
        ReplyTurns::checkFinds('15 100 Kč'),
        Reply::withText('Zapsala jsem, že jsi pryč od středy 2. do pátku 4. září. Adam ti pořád dluží.'),
        ReplyTurns::checkPasses(),
    ]);
    $rebuke = turnEndRebuke($model, 2);
    [$said, $json] = explode(' '.sprintf(ReturnedAnswer::DONE, ''), $rebuke);
    $steps = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

    expect($model->remaining())->toBe(0)
        ->and($said)->toContain('15 100 Kč')->toEndWith(ReturnedAnswer::NAMED_ONLY)
        ->and($steps)->toHaveCount(1)
        ->and($steps[0])->toMatchArray(['kind' => 'did', 'change' => StepChange::AbsenceRecorded->value])->toHaveKey('period')
        ->and(turnEndLast($scene)['text'])->toBe('Zapsala jsem, že jsi pryč od středy 2. do pátku 4. září. Adam ti pořád dluží.');
});

it('výčet nese jen kroky tohoto tahu a částku nákladu ve tvaru k vyslovení, ne v haléřích', function () {
    $scene = turnEndScene($this);
    $earlier = TradesmanTurns::ask($scene, 'Jsem pryč od 10. do 11. září.', [
        Reply::withToolCall(RecordAbsenceTool::NAME, ['appointments_decided' => false, 'customer_named' => false, 'first_day' => '2026-09-10', 'return_date' => '2026-09-12'], id: 'call_earlier'),
        Reply::withText('Zapsala jsem, že jsi pryč od 10. do 11. září.'),
        ReplyTurns::checkPasses(),
    ]);
    Turns::drainEvents();
    TimeTravel::to($this, '2026-09-01 10:06');
    $model = TradesmanTurns::ask($scene, 'Zapiš náklad 1 250 Kč za cestu. Kolik mi dluží Adam?', [
        Reply::withToolCall(RecordCostTool::NAME, ['job_id' => null, 'overhead' => true, 'total' => 1250, 'currency' => 'CZK', 'description' => 'cesta', 'purchased_on' => '2026-09-01'], id: 'call_cost'),
        Reply::withText('Zapsala jsem náklad 1 250 Kč za cestu. Adam ti dluží 15 100 Kč.'),
        ReplyTurns::checkFinds('15 100 Kč'),
        Reply::withText('Zapsala jsem náklad 1 250 Kč za cestu. Adam ti pořád dluží.'),
        ReplyTurns::checkPasses(),
    ]);
    [, $json] = explode(' '.sprintf(ReturnedAnswer::DONE, ''), turnEndRebuke($model, 2));
    $steps = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

    expect($earlier->remaining())->toBe(0)
        ->and($model->remaining())->toBe(0)
        ->and($steps)->toHaveCount(1)
        ->and($steps[0])->toMatchArray(['kind' => 'did', 'change' => StepChange::CostRecorded->value, 'total' => '1 250 Kč'])
        ->not->toHaveKey('currency')
        ->and($json)->not->toContain(StepChange::AbsenceRecorded->value);
});

it('useknutá odpověď v tahu se zápisem jde zpět s výtkou beze změny: vrací celou odpověď, nic se nepřidá', function () {
    $scene = turnEndScene($this);
    $model = TradesmanTurns::ask($scene, 'Jsem pryč od středy do pátku.', [
        Reply::withToolCall(RecordAbsenceTool::NAME, ['appointments_decided' => false, 'customer_named' => false, 'first_day' => '2026-09-02', 'return_date' => '2026-09-05'], id: 'call_absence'),
        new Reply([new Text('Zapsala jsem, že jsi pryč od')], StopReason::MaxTokens),
        Reply::withText('Zapsala jsem, že jsi pryč od středy 2. do pátku 4. září.'),
        ReplyTurns::checkPasses(),
    ]);

    expect($model->remaining())->toBe(0)
        ->and(turnEndRebuke($model, 2))->toBe(UnfinishedReply::CUT_REBUKE)
        ->and(turnEndLast($scene)['text'])->toBe('Zapsala jsem, že jsi pryč od středy 2. do pátku 4. září.');
});

it('tah, který vrátil odpověď a skončil jen blokem, nepřiloží přemýšlení ani k bloku', function () {
    $scene = turnEndScene($this);
    TradesmanTurns::ask($scene, 'Kdy mám zítra volno?', [
        Reply::withToolCall(FreeTimeTool::NAME, ['from' => '2026-09-02', 'to' => '2026-09-02'], text: 'Mrknu do kalendáře.'),
        new Reply([new Text('Zítra máš')], StopReason::MaxTokens),
        Reply::withText(''),
    ]);
    $blocks = array_values(array_filter(TradesmanTurns::api($scene), fn (array $entry) => $entry['kind'] === 'block'));

    expect($blocks)->not->toBeEmpty()
        ->and(end($blocks)['thinking'])->toBeNull();
});
