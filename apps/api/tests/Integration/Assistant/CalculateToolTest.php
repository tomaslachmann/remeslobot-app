<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\Tools\Calculate\CalculateTool;
use App\Domain\Assistant\Tools\TurnTools;
use Tests\Support\Appointments;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversation\RecordingStream;

/*
 * Kalkulačka `calculate` (#1890, zakladatel 9. 12. 2026: „Vsak mame nastroj na počty, v tom pripade muze“,
 * „Ano, přes nástroj“): součet, rozdíl a násobek částek spočítá kód a výsledek je oporou kontroly částek
 * stejně jako výsledek každého jiného nástroje tahu. Kontrola o kalkulačce nic neví.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

function calculatorScene(): Appointments
{
    ['scene' => $scene] = RecordTools::scene();
    app()->forgetInstance(TurnTools::class);
    TradesmanTurns::install();
    TradesmanTurns::scriptedChecks();

    return $scene;
}

/** @param  array<string, mixed>  $input */
function calculatorCall(array $input, string $text = ''): Reply
{
    return Reply::withToolCall(CalculateTool::NAME, $input, id: 'call_calc', text: $text);
}

/** Výsledek volání nástroje, jak ho dostal model v druhém dotazu tahu: [je chyba, tělo/text]. */
function calculatorResult(FakeModel $model): array
{
    $result = $model->prompts()[1]->messages[2]->content[0];

    return [$result->isError, $result->content];
}

/** @return list<Prompt> */
function calculatorChecks(FakeModel $model): array
{
    return array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === ConversationAnswerCheck::NAME));
}

it('vrátí částku v haléřích i jak se řekne a nic víc nepřidá', function () {
    $scene = calculatorScene();
    $model = TradesmanTurns::ask($scene, 'Kolik je to dohromady?', [
        calculatorCall(['operation' => 'sum', 'amounts' => [300000, 400000]]),
        Reply::withText('Dohromady 7 000 Kč.'),
        ReplyTurns::checkPasses(),
    ]);

    [$isError, $content] = calculatorResult($model);
    $body = json_decode(explode("\n\nV tomto tahu", $content)[0], true, 8, JSON_THROW_ON_ERROR)['body'];

    expect($isError)->toBeFalse()
        ->and($body['amount'])->toBe(700000)
        ->and($body['phrase'])->toBe('7 000 Kč')
        ->and($body['operation'])->toBe('sum');
});

it('odpověď se součtem z kalkulačky projde kontrolou částek jako každý jiný výsledek tahu, ne proudem', function () {
    $scene = calculatorScene();
    $model = TradesmanTurns::ask($scene, 'Rozdělaná faktura je na 3 000 Kč, k tomu přidej 4 000 Kč.', [
        calculatorCall(['operation' => 'sum', 'amounts' => [300000, 400000]], 'Sečtu to, tipuju 6 500 Kč.'),
        Reply::withText('Dohromady to dává 7 000 Kč.'),
        ReplyTurns::checkPasses(),
    ]);

    [$check] = calculatorChecks($model);
    $message = ReplyTurns::firstMessage($check);
    $subject = json_decode(substr($message, (int) strpos($message, "\n") + 1), true, 16, JSON_THROW_ON_ERROR);

    expect($model->remaining())->toBe(0)
        ->and(array_column($subject['results'], 'tool'))->toBe([CalculateTool::NAME])
        ->and($subject['results'][0]['input'])->toEqual(['operation' => 'sum', 'amounts' => [300000, 400000]])
        ->and($subject['results'][0]['result'])->toContain('7 000 Kč')
        ->and($subject['text'])->toBe('Dohromady to dává 7 000 Kč.')
        ->and(json_encode($subject, JSON_UNESCAPED_UNICODE))->not->toContain('6 500')
        ->and(RecordingStream::streamedText())->toBe('')
        ->and(array_column(array_filter(TradesmanTurns::entries($scene), fn (array $entry) => $entry[0] === 'text_assistant'), 1))->toBe([['text' => 'Dohromady to dává 7 000 Kč.']]);
});

it('částka, která v kalkulačce není, neprojde: Bára dostane výtku a další pokus', function () {
    $scene = calculatorScene();
    $model = TradesmanTurns::ask($scene, 'Kolik je 3 000 a 4 000 Kč?', [
        calculatorCall(['operation' => 'sum', 'amounts' => [300000, 400000]]),
        Reply::withText('Dohromady 7 500 Kč.'),
        ReplyTurns::checkFinds('7 500 Kč'),
        Reply::withText('Dohromady 7 000 Kč.'),
        ReplyTurns::checkPasses(),
    ]);

    expect(calculatorChecks($model))->toHaveCount(2)
        ->and(array_column(array_filter(TradesmanTurns::entries($scene), fn (array $entry) => $entry[0] === 'text_assistant'), 1))->toBe([['text' => 'Dohromady 7 000 Kč.']]);
});

it('neplatný vstup vrátí modelu chybu s větou, co opravit (schéma hlídá tvar, nástroj i smysl)', function (array $input, string $hint) {
    $scene = calculatorScene();
    $model = TradesmanTurns::ask($scene, 'Spočítej to.', [calculatorCall($input), Reply::withText('Nepovedlo se.'), ReplyTurns::checkPasses()]);

    [$isError, $content] = calculatorResult($model);

    expect($isError)->toBeTrue()->and($content)->toContain($hint);
})->with([
    'neznámý druh' => [['operation' => 'divide', 'amounts' => [100]], 'neodpovídá schématu'],
    'částky s desetinnou tečkou' => [['operation' => 'sum', 'amounts' => [100.5, 200]], 'neodpovídá schématu'],
    'částky textem' => [['operation' => 'sum', 'amounts' => ['3 000 Kč', '4 000 Kč']], 'neodpovídá schématu'],
    'rozdíl tří částek' => [['operation' => 'subtract', 'amounts' => [1, 2, 3]], 'dvě částky'],
    'množství slovem' => [['operation' => 'multiply', 'amounts' => [100], 'quantity' => 'dva'], 'desetinné číslo'],
]);

it('odečte a vynásobí jako položka faktury', function () {
    $scene = calculatorScene();
    $model = TradesmanTurns::ask($scene, 'Spočítej cenu.', [
        calculatorCall(['operation' => 'multiply', 'amounts' => [12345], 'quantity' => '1.5']),
        Reply::withText('Hotovo.'),
        ReplyTurns::checkPasses(),
    ]);

    [, $content] = calculatorResult($model);
    $body = json_decode(explode("\n\nV tomto tahu", $content)[0], true, 8, JSON_THROW_ON_ERROR)['body'];

    expect($body['amount'])->toBe(18518)->and($body['phrase'])->toBe('185,18 Kč');
});
