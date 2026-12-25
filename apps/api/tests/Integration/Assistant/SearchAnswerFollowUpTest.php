<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\Canonical\Codec;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Kinds\SearchAnswer\SearchAnswerCheck;
use App\Domain\Assistant\Internal\TurnRestore;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\SearchAnswer\SearchAnswerChannel;
use App\Domain\Assistant\Subjects\DrawerSearch\DrawerSearchTurnSubject;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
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
 * čtení. Oporu částkám, počtům a součtům dávají jen záznamy pod větou a součty; dřívější věty ve vlákně ne (`follow_up`
 * v podkladech). Stav ani závěrečný text navazujícího hledání kontrolu neobejdou.
 * „Teď“ je pondělí 9. 11. 2026 10:00, navazující otázka 10:05.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | doplňující otázka, Bára zopakuje částku z minulé odpovědi bez nového čtení | věta neodejde, nález vede k {total:n} z get_total; po get_total odejde aktuální částka |
 * | doplňující otázka, částka z `get_total` tohoto tahu | odejde přes {total:n}; podklady kontroly jako u prvního hledání a navíc `follow_up` |
 * | doplňující otázka, Bára odpoví závěrečným textem se starou částkou | text se neuloží, jádro vynutí `answer_search` a ten projde kontrolou |
 * | doplňující otázka, stav se starou částkou před nástrojem | stav se nezapíše |
 * | věta bez čísla u prvního hledání (bez historie) | jako dnes: bez kontroly |
 * | doplňující otázka bez čísla | kontrola běží (jedno volání navíc) a věta odejde |
 * | uložený krok tahu bez anotací, bez údaje o částech popisu, nebo s rozhovorem, který nejde obnovit | kontrola běží (raději navíc než bez ní) |
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

/** Scéna se sčítaným druhem a první hledání, jehož věta nese číslo a jde do historie celá (bez záznamu s mírou, bez get_total). */
function searchFollowUpScene(TestCase $test): Appointments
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
    $scene = searchFollowUpScene($this);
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
        ->and($subject['follow_up'])->toBeTrue()
        // Dřívější věta ve vlákně kontrole oporu nedává: v podkladech není.
        ->and(json_encode($subject, JSON_UNESCAPED_UNICODE))->not->toContain('Adam ti dluží')
        ->and($finding['error'])->toBeTrue()
        ->and($finding['text'])->toContain('nemá oporu: „23 600 Kč“')->toContain('{total:n}')
        ->and(DrawerTotals::checks($model))->toHaveCount(2)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Teď ti dluží '.SpokenAmount::of(847000 + 1513000).'.');
});

it('doplňující otázka s částkou z get_total tohoto tahu odejde přes {total:n}; podklady kontroly jsou jako u prvního hledání a navíc follow_up', function () {
    $scene = searchFollowUpScene($this);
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
    expect(array_keys(DrawerTotals::checkSubject($check)))->toEqualCanonicalizing(['sentence', 'today', 'totals', 'records', 'follow_up'])
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Teď ti dluží '.SpokenAmount::of(847000 + 1513000).'.');
});

it('doplňující otázka zodpovězená závěrečným textem se starou částkou: text se neuloží, jde Báře zpět a odpověď přes answer_search projde kontrolou', function () {
    $scene = searchFollowUpScene($this);
    $id = DrawerSearches::ask($scene, 'A pořád tolik?');
    $adam = DrawerTotals::personId($scene, 'Adam Novák');
    DrawerTotals::known('člověk z přípravy testu: Bára by ho měla z hledání, test ten krok vynechává', $adam);
    $model = FakeModel::swap([
        Reply::withText('Pořád ti dluží 23 600 Kč.'),
        DrawerTotals::answer('Pořád ti dluží 23 600 Kč.', ["people/{$adam}"]),
        ReplyTurns::checkFinds('23 600 Kč'),
        DrawerTotals::getCall(),
        fn (Prompt $prompt): Reply => DrawerTotals::answer('Teď ti dluží {total:1}.', ["summed/{$adam}"], [DrawerTotals::totalIdIn($prompt)], 'call_again'),
        ReplyTurns::checkPasses(),
    ]);

    DrawerSearches::runTurn($scene);

    [$first] = DrawerTotals::checks($model);
    expect($model->remaining())->toBe(0)
        ->and(Turns::inputsOf($model->prompts()[1]).json_encode($model->prompts()[1]->messages, JSON_UNESCAPED_UNICODE))->toContain('přes answer_search')
        ->and(DrawerTotals::checkSubject($first)['sentence'])->toBe('Pořád ti dluží 23 600 Kč.')
        ->and(DrawerTotals::checks($model))->toHaveCount(2)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Teď ti dluží '.SpokenAmount::of(847000 + 1513000).'.');
});

it('doplňující otázka: stav se starou částkou před nástrojem se nezapíše', function () {
    $scene = searchFollowUpScene($this);
    $id = DrawerSearches::ask($scene, 'A pořád tolik?');
    $adam = DrawerTotals::personId($scene, 'Adam Novák');
    DrawerTotals::known('člověk z přípravy testu: Bára by ho měla z hledání, test ten krok vynechává', $adam);
    $seen = [];
    FakeModel::swap([
        Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people']], text: 'Dřív to bylo 23 600 Kč, přepočítám to.', id: 'call_search'),
        function () use (&$seen, $scene, $id, $adam): Reply {
            $seen[] = DrawerSearches::of($scene, $id)->status_text;

            return DrawerTotals::answer('Adam Novák je tvůj zákazník.', ["people/{$adam}"]);
        },
        ReplyTurns::checkPasses(),
    ]);

    DrawerSearches::runTurn($scene);

    expect($seen)->toBe([null])
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Adam Novák je tvůj zákazník.');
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
    $scene = searchFollowUpScene($this);
    $id = DrawerSearches::ask($scene, 'A kdo to je?');
    $adam = DrawerTotals::personId($scene, 'Adam Novák');
    DrawerTotals::known('člověk z přípravy testu: Bára by ho měla z hledání, test ten krok vynechává', $adam);
    $model = FakeModel::swap([DrawerTotals::answer('Adam Novák je tvůj zákazník.', ["people/{$adam}"]), ReplyTurns::checkPasses()]);

    DrawerSearches::runTurn($scene);

    expect(DrawerTotals::checks($model))->toHaveCount(1)
        ->and($model->prompts())->toHaveCount(2)
        ->and(DrawerSearches::of($scene, $id)->answer['sentence'])->toBe('Adam Novák je tvůj zákazník.');
});

it('uložený krok bez anotací, bez údaje o částech popisu nebo s rozhovorem, který nejde obnovit, kontrolu spustí i u prvního hledání bez míry a součtu', function () {
    ['scene' => $scene] = DrawerTotals::scene();
    TimeTravel::to($this, '2026-11-09 10:00');
    $id = DrawerSearches::ask($scene, 'Kdo je Adam?');
    FakeModel::swap([Reply::withText('Adam je zákazník.')]);
    DrawerSearches::runTurn($scene);
    $turnId = (string) DrawerSearches::of($scene, $id)->turn_id;
    $turn = new AssistantTurn($turnId, $scene->company->id, AssistantMode::DrawerSearch, DrawerSearchTurnSubject::NAME, $scene->workerId, null, $id, 'test-1', CarbonImmutable::now());
    $draft = new Draft('Adam je zákazník.', 'Adam je zákazník.', basis: ['records' => [], 'measured' => false, 'totals' => [], 'actor' => Actor::assistantFor($scene->company->id, $scene->workerId)]);
    $before = app(SearchAnswerChannel::class)->checks(app(TurnRestore::class)->turn($turn), $draft);
    // Tah z doby před anotacemi nebo před údajem o částech popisu: jestli historii dostal, se neví.
    $callId = app(TurnRestore::class)->turn($turn)->steps()->lastReply()?->model_call_id;
    $unknown = [];
    foreach ([null, (object) ['tool_memory' => []]] as $annotations) {
        $legacy = new Prompt('Původní hledání.', [Message::user('{}')], Prompt::PURPOSE_TURN, annotations: $annotations);
        DB::connection(Connections::OWNER)->table('model_calls')->where('id', $callId)->update(['request' => Codec::toCanonical($legacy)]);
        $unknown[] = app(SearchAnswerChannel::class)->checks(app(TurnRestore::class)->turn($turn), $draft);
    }
    // Krok míří na záznam volání, který není: obnovit nejde, stejně jako u záznamu, který kodek nepřečte.
    DB::connection(Connections::OWNER)->table('assistant_turn_steps')->where('turn_id', $turnId)->where('kind', 'model_reply')->update(['model_call_id' => (string) Str::uuid7()]);

    expect($before)->toBeFalse()
        ->and($unknown)->toBe([true, true])
        ->and(app(TurnRestore::class)->turn($turn)->prompt())->toBeNull()
        ->and(app(SearchAnswerChannel::class)->checks(app(TurnRestore::class)->turn($turn), $draft))->toBeTrue()
        ->and(app(SearchAnswerChannel::class)->checkKind())->toBe(SearchAnswerCheck::NAME);
});
