<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Text;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use Tests\Support\Appointments;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversation\RecordingStream;
use Tests\Support\Drawer\SummedRecordKind;
use Tests\TestCase;

/*
 * Částky v odpovědi řemeslníkovi z paměti nástrojů (#1717, zakladatel 1. 12. 2026: „Kód hlídá i částky z paměti
 * (Doporučeno)“): částka musí mít oporu ve výsledku nástroje z téhož tahu, nebo ji řekl řemeslník. První zpráva
 * přečte výpis dlužníků (`list_records`), ten se do druhé zprávy přehraje pamětí nástrojů; kontrola proto ve druhé
 * zprávě běží, i když tah nesčítal.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „Kolik mi ještě dluží?“, Bára výpis přečte znovu a řekne částku z něj | odejde po kontrole, oporou je výsledek z tohoto tahu |
 * | Bára řekne částku z výsledku nástroje v tomto tahu | odejde jako dnes |
 * | Bára zopakuje částku, kterou řemeslník právě řekl | odejde; kontrola má jeho slova |
 * | Bára dopočítá částku z paměti a řekne ji | kód odpověď vrátí s radou přečíst stav znovu, Bára si stav přečte |
 * | tah bez paměti i bez součtu | kontrola neběží, odpověď jde proudem ({@see ConversationTotalsTest}) |
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

/** Scéna s dlužníky a první zpráva, která přečte výpis: do druhé zprávy ho přehraje paměť nástrojů. */
function amountsScene(TestCase $test): Appointments
{
    ['scene' => $scene] = RecordTools::scene();
    SummedRecordKind::register(['Adam Novák' => 'payer-net', 'Bedřich Novák' => 'cash']);
    app()->forgetInstance(TurnTools::class);
    TradesmanTurns::install();
    TradesmanTurns::scriptedChecks();
    TimeTravel::to($test, '2026-09-01 10:00');

    $first = TradesmanTurns::ask($scene, 'Kdo mi dluží?', [amountsList('call_first'), Reply::withText('Dluží ti Adam a Bedřich.')]);
    expect(amountsChecks($first))->toBe([]);
    Turns::drainEvents();
    // Paměť přehrává jen dřívější tahy: druhá zpráva přijde o pár minut později.
    TimeTravel::to($test, '2026-09-01 10:04');

    return $scene;
}

function amountsList(string $id): Reply
{
    return Reply::withToolCall(ListRecordsTool::NAME, ['kind' => SummedRecordKind::NAME], id: $id);
}

/** @return list<Prompt> */
function amountsChecks(FakeModel $model): array
{
    return array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === ConversationAnswerCheck::NAME));
}

/** @return array<string, mixed> */
function amountsSubject(Prompt $check): array
{
    $message = ReplyTurns::firstMessage($check);

    return json_decode(substr($message, (int) strpos($message, "\n") + 1), true, 16, JSON_THROW_ON_ERROR);
}

/** @return list<string> */
function amountsAnswers(Appointments $scene): array
{
    return array_values(array_map(fn (array $entry) => $entry[1]['text'], array_filter(TradesmanTurns::entries($scene), fn (array $entry) => $entry[0] === TextAssistantKind::NAME)));
}

it('výpis jen v paměti: Bára ho přečte znovu, řekne částku z něj a odpověď odejde po kontrole s výsledkem z tohoto tahu', function () {
    $scene = amountsScene($this);
    $model = TradesmanTurns::ask($scene, 'Kolik mi ještě dluží?', [amountsList('call_again'), Reply::withText('Adam ti dluží 12 100 Kč.'), ReplyTurns::checkPasses()]);

    [$check] = amountsChecks($model);
    $subject = amountsSubject($check);

    expect($model->remaining())->toBe(0)
        ->and(array_keys($subject))->toBe(['text', 'today', 'results', 'tradesman_said'])
        ->and(array_column($subject['results'], 'tool'))->toBe([ListRecordsTool::NAME])
        ->and($subject['results'][0]['result'])->toContain('Adam Novák')
        ->and(amountsAnswers($scene))->toBe(['Dluží ti Adam a Bedřich.', 'Adam ti dluží 12 100 Kč.']);
});

it('částka z výsledku nástroje v tomto tahu odejde a oporou je jen jeho výsledek, ne výpis z dřívější zprávy', function () {
    $scene = amountsScene($this);
    $model = TradesmanTurns::ask($scene, 'A kolik dluží Bedřich?', [amountsList('call_now'), Reply::withText('Bedřich ti dluží 3 000 Kč.'), ReplyTurns::checkPasses()]);

    $subject = amountsSubject(amountsChecks($model)[0]);

    expect($subject['results'])->toHaveCount(1)
        ->and(amountsAnswers($scene)[1])->toBe('Bedřich ti dluží 3 000 Kč.');
});

it('částku, kterou řemeslník právě řekl, Bára zopakuje: kontrola dostane jeho slova a odpověď odejde', function () {
    $scene = amountsScene($this);
    $model = TradesmanTurns::ask($scene, 'Adam mi dneska poslal 5 000 Kč.', [Reply::withText('Super, Adam ti poslal 5 000 Kč.'), ReplyTurns::checkPasses()]);

    $subject = amountsSubject(amountsChecks($model)[0]);

    expect(json_encode($subject['tradesman_said'], JSON_UNESCAPED_UNICODE))->toContain('Adam mi dneska poslal 5 000 Kč.')
        ->and($subject['results'])->toBe([])
        ->and(amountsAnswers($scene)[1])->toBe('Super, Adam ti poslal 5 000 Kč.');
});

it('částka dopočítaná z paměti neodejde: Bára dostane radu přečíst stav znovu, přečte ho a opravená odpověď odejde', function () {
    $scene = amountsScene($this);
    $model = TradesmanTurns::ask($scene, 'Kolik mi ještě dluží?', [
        Reply::withText('Celkem ti dluží 15 100 Kč.'),
        ReplyTurns::checkFinds('15 100 Kč'),
        amountsList('call_reread'),
        Reply::withText('Adam ti dluží 12 100 Kč a Bedřich 3 000 Kč.'),
        ReplyTurns::checkPasses(),
    ]);

    $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));
    $rebuke = array_last($turn[1]->messages)->content[0];
    $checks = amountsChecks($model);

    expect($model->remaining())->toBe(0)
        ->and($rebuke)->toBeInstanceOf(Text::class)
        ->and($rebuke->text)->toContain('15 100 Kč')->toContain('přečti si ji teď znovu')
        ->and(amountsSubject($checks[0])['results'])->toBe([])
        ->and(array_column(amountsSubject($checks[1])['results'], 'tool'))->toBe([ListRecordsTool::NAME])
        ->and(amountsAnswers($scene))->toBe(['Dluží ti Adam a Bedřich.', 'Adam ti dluží 12 100 Kč a Bedřich 3 000 Kč.'])
        ->and(RecordingStream::streamedText())->toContain('Celkem ti dluží 15 100 Kč.');
});
