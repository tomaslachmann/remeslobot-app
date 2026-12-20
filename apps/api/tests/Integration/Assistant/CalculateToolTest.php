<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\Modes\Tradesman\Totals\TotalsCheck;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\Calculate\CalculateTool;
use App\Domain\Assistant\Tools\GetAccountOverview\GetAccountOverviewTool;
use App\Domain\Assistant\Tools\JobWorkBalance\JobWorkBalanceTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Conversation\Kinds\EntryThinking;
use App\Domain\Conversation\Kinds\TextAssistant\QuickReplies;
use App\Domain\Units\Money\MoneyInput;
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

it('částky bere jako číslo, jak zní, a výsledek vrátí jen tak, jak se řekne: haléře modelu nejdou (#2069)', function () {
    $scene = calculatorScene();
    $model = TradesmanTurns::ask($scene, 'Kolik je to dohromady?', [
        calculatorCall(['operation' => 'sum', 'amounts' => [3000, 4000]]),
        Reply::withText('Dohromady 7 000 Kč.'),
        ReplyTurns::checkPasses(),
    ]);

    [$isError, $content] = calculatorResult($model);
    $body = json_decode(explode("\n\nV tomto tahu", $content)[0], true, 8, JSON_THROW_ON_ERROR)['body'];

    expect($isError)->toBeFalse()
        ->and($body)->toBe(['operation' => 'sum', 'currency' => 'CZK', 'phrase' => '7 000 Kč', 'use' => $body['use']])
        ->and($body['use'])->not->toContain('haléř');
});

it('odpověď se součtem z kalkulačky projde kontrolou částek jako každý jiný výsledek tahu, ne proudem', function () {
    $scene = calculatorScene();
    $model = TradesmanTurns::ask($scene, 'Rozdělaná faktura je na 3 000 Kč, k tomu přidej 4 000 Kč.', [
        calculatorCall(['operation' => 'sum', 'amounts' => [3000, 4000]], 'Sečtu to, tipuju 6 500 Kč.'),
        Reply::withText('Dohromady to dává 7 000 Kč.'),
        ReplyTurns::checkPasses(),
    ]);

    [$check] = calculatorChecks($model);
    $message = ReplyTurns::firstMessage($check);
    $subject = json_decode(substr($message, (int) strpos($message, "\n") + 1), true, 16, JSON_THROW_ON_ERROR);

    expect($model->remaining())->toBe(0)
        ->and(array_column($subject['results'], 'tool'))->toBe([CalculateTool::NAME])
        ->and($subject['results'][0]['input'])->toEqual(['operation' => 'sum', 'amounts' => [3000, 4000]])
        ->and($subject['results'][0]['result'])->toContain('7 000 Kč')
        ->and($subject['text'])->toBe('Dohromady to dává 7 000 Kč.')
        ->and(json_encode($subject, JSON_UNESCAPED_UNICODE))->not->toContain('6 500')
        ->and(RecordingStream::streamedText())->toBe('')
        ->and(array_filter(RecordingStream::messages(), fn (string $message) => str_starts_with($message, 'thinking_delta:')))->toBe([])
        ->and(array_column(array_filter(TradesmanTurns::entries($scene), fn (array $entry) => $entry[0] === 'text_assistant'), 1))->toBe([['text' => 'Dohromady to dává 7 000 Kč.']]);
});

it('částka, která v kalkulačce není, neprojde: Bára dostane výtku a další pokus', function () {
    $scene = calculatorScene();
    $model = TradesmanTurns::ask($scene, 'Kolik je 3 000 a 4 000 Kč?', [
        calculatorCall(['operation' => 'sum', 'amounts' => [3000, 4000]]),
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
    'neznámý druh' => [['operation' => 'modulo', 'amounts' => [100]], 'neodpovídá schématu'],
    'částky textem' => [['operation' => 'sum', 'amounts' => ['3 000 Kč', '4 000 Kč']], 'neodpovídá schématu'],
    'částka se třemi desetinnými místy' => [['operation' => 'sum', 'amounts' => [100.555, 200]], MoneyInput::INVALID],
    'záporná částka: rozdíl je subtract, ne znaménko' => [['operation' => 'sum', 'amounts' => [300, -100]], CalculateTool::NEGATIVE],
    'záporná desetinná částka' => [['operation' => 'sum', 'amounts' => [300, -0.5]], 'subtract'],
    'částka za mezí přesnosti' => [['operation' => 'sum', 'amounts' => [PHP_INT_MAX, 1]], MoneyInput::INVALID],
    'rozdíl tří částek' => [['operation' => 'subtract', 'amounts' => [1, 2, 3]], 'dvě částky'],
    'množství slovem' => [['operation' => 'multiply', 'amounts' => [100], 'quantity' => 'dva'], 'desetinné číslo'],
    'množství jako číslo' => [['operation' => 'multiply', 'amounts' => [100], 'quantity' => 2.5], 'neodpovídá schématu'],
    'množství se čtyřmi desetinnými místy' => [['operation' => 'multiply', 'amounts' => [100], 'quantity' => '1.2345'], 'desetinné číslo'],
    'množství v exponentu' => [['operation' => 'multiply', 'amounts' => [100], 'quantity' => '1e3'], 'desetinné číslo'],
    'žádné částky' => [['operation' => 'sum', 'amounts' => []], 'neprázdný seznam'],
    'dělení nulou' => [['operation' => 'divide', 'amounts' => [100], 'quantity' => '0.0'], 'Nulou dělit nejde'],
    'přetečení výsledku přes nástroj (vstup pod mezí, výsledek ne)' => [['operation' => 'multiply', 'amounts' => [9000000000000], 'quantity' => '999999'], 'moc velký'],
]);

it('záporný rozdíl se řekne se znaménkem', function () {
    $model = TradesmanTurns::ask(calculatorScene(), 'Kolik zbývá?', [
        calculatorCall(['operation' => 'subtract', 'amounts' => [1, 2.5]]),
        Reply::withText('Chybí 1,50 Kč.'),
        ReplyTurns::checkPasses(),
    ]);

    [, $content] = calculatorResult($model);

    expect(json_decode(explode("\n\nV tomto tahu", $content)[0], true, 8, JSON_THROW_ON_ERROR)['body']['phrase'])->toBe('-1,50 Kč');
});

it('tah s kalkulačkou je tah se součtem: nástroje registr hlásí markerem, ne seznamem jmen', function () {
    calculatorScene();

    expect(app(TotalsCheck::class)->tools())->toEqualCanonicalizing([CalculateTool::NAME, 'get_total', JobWorkBalanceTool::NAME, GetAccountOverviewTool::NAME]);
});

it('otázka po kalkulačce: odpověď, která kontrolou projde, nese i rychlé odpovědi; přemýšlení se v tahu se součtem zahazuje (#1889)', function () {
    $scene = calculatorScene();
    TradesmanTurns::ask($scene, 'Rozdělaná faktura je 3 000 Kč, přidej 4 000 Kč.', [
        calculatorCall(['operation' => 'sum', 'amounts' => [3000, 4000]], 'Sečtu to.'),
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Mám to dát na fakturu?', 'options' => ['Ano', 'Ne']], id: 'call_ask'),
        Reply::withText('Dohromady 7 000 Kč.'),
        ReplyTurns::checkPasses(),
    ]);

    $entry = array_values(array_filter(TradesmanTurns::entries($scene), fn (array $entry) => $entry[0] === 'text_assistant'))[0][1];

    expect($entry['text'])->toContain('7 000 Kč')->toContain('Mám to dát na fakturu?')
        ->and($entry[QuickReplies::FIELD])->toBe(['Ano', 'Ne'])
        ->and($entry)->not->toHaveKey(EntryThinking::FIELD);
});

it('podklady kontroly nesou volání calculate se vstupem, ale ne ask_for_decision', function () {
    $scene = calculatorScene();
    $model = TradesmanTurns::ask($scene, 'Kolik je to dohromady?', [
        calculatorCall(['operation' => 'sum', 'amounts' => [3000, 4000]]),
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Mám to dát na fakturu?', 'options' => ['Ano', 'Ne']], id: 'call_ask'),
        Reply::withText('Dohromady 7 000 Kč.'),
        ReplyTurns::checkPasses(),
    ]);

    $message = ReplyTurns::firstMessage(calculatorChecks($model)[0]);
    $results = json_decode(substr($message, (int) strpos($message, "\n") + 1), true, 16, JSON_THROW_ON_ERROR)['results'];

    expect(array_column($results, 'tool'))->toBe([CalculateTool::NAME])
        ->and($results[0]['input'])->toMatchArray(['operation' => 'sum', 'amounts' => [3000, 4000]]);
});

it('vydělí částku a řekne ji i slovy', function () {
    $scene = calculatorScene();
    $model = TradesmanTurns::ask($scene, 'Rozdělím 5 950 Kč mezi tři.', [
        calculatorCall(['operation' => 'divide', 'amounts' => [5950], 'quantity' => '3']),
        Reply::withText('Vyjde to 1 983,33 Kč na osobu.'),
        ReplyTurns::checkPasses(),
    ]);

    [$isError, $content] = calculatorResult($model);
    $body = json_decode(explode("\n\nV tomto tahu", $content)[0], true, 8, JSON_THROW_ON_ERROR)['body'];

    expect($isError)->toBeFalse()
        ->and($body['operation'])->toBe('divide')
        ->and($body)->not->toHaveKey('amount')
        ->and($body['phrase'])->toBe('1 983,33 Kč');
});

it('odečte a vynásobí jako položka faktury', function () {
    $scene = calculatorScene();
    $model = TradesmanTurns::ask($scene, 'Spočítej cenu.', [
        calculatorCall(['operation' => 'multiply', 'amounts' => [123.45], 'quantity' => '1.5']),
        Reply::withText('Hotovo.'),
        ReplyTurns::checkPasses(),
    ]);

    [, $content] = calculatorResult($model);
    $body = json_decode(explode("\n\nV tomto tahu", $content)[0], true, 8, JSON_THROW_ON_ERROR)['body'];

    expect($body['phrase'])->toBe('185,18 Kč');
});

it('převod je jeden, u vstupu: celé i desetinné číslo dá stejný výsledek jako haléře v kódu', function (array $amounts, string $phrase) {
    $model = TradesmanTurns::ask(calculatorScene(), 'Sečti to.', [
        calculatorCall(['operation' => 'sum', 'amounts' => $amounts]),
        Reply::withText('Hotovo.'),
        ReplyTurns::checkPasses(),
    ]);

    [$isError, $content] = calculatorResult($model);

    expect($isError)->toBeFalse()
        ->and(json_decode(explode("\n\nV tomto tahu", $content)[0], true, 8, JSON_THROW_ON_ERROR)['body']['phrase'])->toBe($phrase);
})->with([
    'koruny' => [[380, 1200], '1 580 Kč'],
    'desetinná' => [[1200.5, 0.5], '1 201 Kč'],
    'zápis desetinného čísla' => [[0.1, 0.2], '0,30 Kč'],
    'nula' => [[0, 380.0], '380 Kč'],
]);
