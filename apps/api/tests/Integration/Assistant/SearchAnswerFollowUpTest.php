<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Kinds\SearchAnswer\SearchAnswerCheck;
use App\Domain\Assistant\Internal\TurnRestore;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\SearchAnswer\SearchAnswerChannel;
use App\Domain\Assistant\Subjects\DrawerSearch\DrawerSearchTurnSubject;
use App\Domain\Assistant\Tools\GetTotal\GetTotalTool;
use App\Domain\Documents\Totals\SpokenAmount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\DrawerSearches;
use Tests\Support\Assistant\DrawerTotals;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\TestCase;

/*
 * Kontrola věty hledání u navazující otázky (#1734, rodič #1492): když tah dostal historii vlákna (#1718), běží kontrola
 * věty vždy, i bez záznamu druhu s mírou a bez součtu. Z historie by Bára mohla zopakovat dřívější číslo bez nového
 * čtení. Oporu dávají záznamy pod větou, součty a výsledky nástrojů z tohoto tahu; dřívější věty ve vlákně ne.
 * „Teď“ je pondělí 9. 11. 2026 10:00, navazující otázka 10:05.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | doplňující otázka, Bára zopakuje částku z minulé odpovědi bez nového čtení | věta neodejde, nález vede k {total:n} z get_total; po get_total odejde aktuální částka |
 * | doplňující otázka, částka z `get_total` tohoto tahu | odejde; kontrola má výsledek get_total z tohoto tahu |
 * | věta bez čísla u prvního hledání (bez historie) | jako dnes: bez kontroly |
 * | doplňující otázka bez čísla | kontrola běží (jedno volání navíc) a věta odejde |
 * | rozhovor tahu nejde obnovit | kontrola běží (raději navíc než bez ní) |
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

/** Scéna se sčítaným druhem a první hledání, jehož věta nese číslo a jde do historie celá (bez záznamu s mírou, bez get_total). */
function followUpScene(TestCase $test): Appointments
{
    ['scene' => $scene] = DrawerTotals::scene();
    TimeTravel::to($test, '2026-11-09 10:00');
    DrawerSearches::ask($scene, 'Kolik mi dluží Adam?');
    FakeModel::swap([Reply::withText('Adam ti dluží 23 600 Kč.')]);
    DrawerSearches::runTurn($scene);
    TimeTravel::to($test, '2026-11-09 10:05');

    return $scene;
}

it('doplňující otázka se starou částkou bez nového čtení: věta neodejde, nález vede k {total:n}, po get_total odejde aktuální částka', function () {
    $scene = followUpScene($this);
    $id = DrawerSearches::ask($scene, 'A pořád tolik?');
    $adam = DrawerTotals::personId($scene, 'Adam Novák');
    DrawerTotals::known('člověk z přípravy testu: Bára by ho měla z hledání, test ten krok vynechává', $adam);
    $model = FakeModel::swap([
        DrawerTotals::answer('Pořád ti dluží 23 600 Kč.', ["people/{$adam}"], id: 'call_old'),
        ReplyTurns::checkFinds('23 600 Kč'),
        DrawerTotals::getCall(),
        fn (Prompt $prompt): Reply => DrawerTotals::answer('Teď ti dluží {total:1}.', ["summed/{$adam}"], [DrawerTotals::totalIdIn($prompt)]),
        ReplyTurns::checkPasses(),
    ]);

    DrawerSearches::runTurn($scene);

    [$first] = DrawerTotals::checks($model);
    $subject = DrawerTotals::checkSubject($first);
    [$finding] = DrawerTotals::toolResults($model);
    expect($model->prompts()[0]->system)->toContain('Adam ti dluží 23 600 Kč.')
        ->and($subject['sentence'])->toBe('Pořád ti dluží 23 600 Kč.')
        ->and($subject['results'])->toBe([])
        // Dřívější věta ve vlákně kontrole oporu nedává: v podkladech není.
        ->and(json_encode($subject, JSON_UNESCAPED_UNICODE))->not->toContain('Adam ti dluží')
        ->and($finding['error'])->toBeTrue()
        ->and($finding['text'])->toContain('nemá oporu: „23 600 Kč“')->toContain('{total:n}')
        ->and(DrawerTotals::checks($model))->toHaveCount(2)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Teď ti dluží '.SpokenAmount::of(847000 + 1513000).'.');
});

it('doplňující otázka s částkou z get_total tohoto tahu odejde a kontrola má výsledek get_total jako oporu', function () {
    $scene = followUpScene($this);
    $id = DrawerSearches::ask($scene, 'A kolik teď?');
    $adam = DrawerTotals::personId($scene, 'Adam Novák');
    DrawerTotals::known('člověk z přípravy testu: get_total záznamy nevrací, Bára by ho měla z hledání', $adam);
    $model = FakeModel::swap([
        DrawerTotals::getCall(),
        fn (Prompt $prompt): Reply => DrawerTotals::answer('Teď ti dluží {total:1}.', ["summed/{$adam}"], [DrawerTotals::totalIdIn($prompt)]),
        ReplyTurns::checkPasses(),
    ]);

    DrawerSearches::runTurn($scene);

    [$check] = DrawerTotals::checks($model);
    $results = DrawerTotals::checkSubject($check)['results'];
    expect(array_column($results, 'tool'))->toBe([GetTotalTool::NAME])
        ->and($results[0]['result'])->toContain(SpokenAmount::of(847000 + 1513000))
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Teď ti dluží '.SpokenAmount::of(847000 + 1513000).'.');
});

it('věta bez čísla u prvního hledání jde jako dnes bez kontroly', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    TimeTravel::to($this, '2026-11-09 10:00');
    $id = DrawerSearches::ask($scene, 'Kdo je Adam?');
    $adam = DrawerTotals::personId($scene, 'Adam Novák');
    DrawerTotals::known('člověk z přípravy testu: Bára by ho měla z hledání, test ten krok vynechává', $adam);
    $model = FakeModel::swap([DrawerTotals::answer('Adam Novák je tvůj zákazník.', ["people/{$adam}"])]);

    DrawerSearches::runTurn($scene);

    expect($model->prompts()[0]->system)->not->toContain('"history"')
        ->and(DrawerTotals::checks($model))->toBe([])
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Adam Novák je tvůj zákazník.');
});

it('doplňující otázka bez čísla: kontrola běží jedním voláním navíc a věta odejde', function () {
    $scene = followUpScene($this);
    $id = DrawerSearches::ask($scene, 'A kdo to je?');
    $adam = DrawerTotals::personId($scene, 'Adam Novák');
    DrawerTotals::known('člověk z přípravy testu: Bára by ho měla z hledání, test ten krok vynechává', $adam);
    $model = FakeModel::swap([DrawerTotals::answer('Adam Novák je tvůj zákazník.', ["people/{$adam}"]), ReplyTurns::checkPasses()]);

    DrawerSearches::runTurn($scene);

    expect(DrawerTotals::checks($model))->toHaveCount(1)
        ->and($model->prompts())->toHaveCount(2)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Adam Novák je tvůj zákazník.');
});

it('rozhovor tahu, který nejde obnovit, kontrolu spustí i bez míry a součtu', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    // Tah bez uloženého kroku: obnovit není co, stejně jako u záznamu, který kodek nepřečte.
    $turn = new AssistantTurn((string) Str::uuid7(), $scene->company->id, AssistantMode::DrawerSearch, DrawerSearchTurnSubject::NAME, $scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $draft = new Draft('Adam je zákazník.', 'Adam je zákazník.', basis: ['records' => [], 'measured' => false, 'totals' => [], 'actor' => Actor::assistantFor($scene->company->id, $scene->workerId)]);

    expect(app(TurnRestore::class)->prompt($turn))->toBeNull()
        ->and(app(SearchAnswerChannel::class)->checks($turn, $draft))->toBeTrue()
        ->and(app(SearchAnswerChannel::class)->checkKind())->toBe(SearchAnswerCheck::NAME);
});
