<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ToolMemory\ToolMemoryErasure;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\DrawerSearches;
use Tests\Support\Assistant\DrawerTotals;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;

/*
 * Vlákno hledání v šuplíku (#1718, rodič #1492): doplňující otázka v liště naváže na předchozí otázku a odpověď téhož
 * člověka. Navazuje se dvojím: dřívější otázky a věty odpovědí (klíč `history` v popisu hledání) a výsledky nástrojů
 * (paměť nástrojů režimu). Vlákno je okno posledních 4 dokončených hledání nejvýš 4 hodiny starých. Zda nová otázka
 * navazuje, posuzuje model; server jen drží okno a hranice. „Teď“ je pondělí 9. 11. 2026 10:00, další otázka 10:05.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „Kolik Novákových?“ a pak „A ten druhý?“ | druhá otázka dostane otázku, větu i výsledek hledání; adresu vezme z paměti, bez nového hledání |
 * | první otázka | v popisu hledání není `history` ani blok paměti |
 * | otázka po delší době (mimo 4 hodiny) | nenaváže: bez historie i paměti, jako dnes |
 * | pátá otázka v okně | historie nese poslední čtyři, nejstarší vypadne |
 * | zrušené hledání | ve vlákně není |
 * | kolega, jiná firma | nic z cizího hledání |
 * | rozhovor řemeslníka a hledání | výsledky se nepřenáší ani jedním směrem |
 * | „zapomeň“ (smazaná paměť nástrojů firmy) | výsledky se nepřehrají, věty dřívějších odpovědí zůstávají (jako historie rozhovoru) |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    ['scene' => $this->scene] = RecordTools::scene();
    TimeTravel::to($this, '2026-11-09 10:00');
    TradesmanTurns::install();
    Turns::drainEvents();

    /**
     * Hledání `$question` v čase `$at`: Bára najde Nováky a odpoví `$sentence` přes `answer_search`; vrátí model tahu.
     * Navazující otázka jde přes kontrolu věty (#1734), proto je v scénáři i její verdikt (první otázka ho nevyužije).
     */
    $this->search = function (Appointments $scene, string $question, string $at, string $sentence = 'Nováky máš tři.') {
        TimeTravel::to($this, $at);
        DrawerSearches::ask($scene, $question);
        $model = FakeModel::swap([Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people']], id: 'call_search'), DrawerTotals::answer($sentence), ReplyTurns::checkPasses()]);
        DrawerSearches::runTurn($scene);

        return $model;
    };
    $this->system = fn (FakeModel $model): string => $model->prompts()[0]->system;
});

afterEach(fn () => Turns::repairInserts());

it('„Kolik Novákových?“ a pak „A ten druhý?“: druhá otázka dostane otázku, větu i výsledek a adresu vezme z paměti bez nového hledání', function () {
    ($this->search)($this->scene, 'Kolik mám Novákových?', '2026-11-09 10:00');
    TimeTravel::to($this, '2026-11-09 10:05');
    DrawerSearches::ask($this->scene, 'A ten druhý?');

    $model = FakeModel::swap([
        function (Prompt $prompt) {
            $remembered = ToolMemories::remembered($prompt, SearchRecordsTool::NAME);
            $items = RecordTools::body(explode("\n\n", $remembered['result'])[0])['items'];

            return Reply::withToolCall(GetRecordTool::NAME, ['address' => $items[1]['address']], id: 'call_get');
        },
        DrawerTotals::answer('Bedřich.'),
        ReplyTurns::checkPasses(),
    ]);
    DrawerSearches::runTurn($this->scene);

    $system = ($this->system)($model);
    [$read] = DrawerTotals::toolResults($model);
    expect($system)->toContain('"history"')->toContain('Kolik mám Novákových?')->toContain('Nováky máš tři.')
        ->and(ToolMemories::replayed($model))->toBeTrue()
        ->and($read['error'])->toBeFalse()
        ->and(DrawerTotals::toolResults($model))->toHaveCount(1)
        // Otázka tahu je ve vstupu, ne v historii.
        ->and(substr_count($system, 'A ten druhý?'))->toBe(0)
        ->and(Turns::inputsOf($model->prompts()[0]))->toContain('A ten druhý?');
});

it('první otázka: v popisu hledání není historie ani blok paměti', function () {
    $model = ($this->search)($this->scene, 'Kolik mám Novákových?', '2026-11-09 10:00');

    expect(($this->system)($model))->not->toContain('"history"')
        ->and(ToolMemories::replayed($model))->toBeFalse();
});

it('otázka po delší době než 4 hodiny nenaváže: bez historie i paměti, jako dnes', function () {
    ($this->search)($this->scene, 'Kolik mám Novákových?', '2026-11-09 10:00');
    $model = ($this->search)($this->scene, 'Kdy jsem byl u Nováka?', '2026-11-09 14:01');

    expect(($this->system)($model))->not->toContain('"history"')->not->toContain('Kolik mám Novákových?')
        ->and(ToolMemories::replayed($model))->toBeFalse();
});

it('v okně jsou poslední čtyři dokončená hledání: nejstarší pátá otázka vypadne', function () {
    foreach (['Otázka jedna', 'Otázka dvě', 'Otázka tři', 'Otázka čtyři', 'Otázka pět'] as $i => $question) {
        ($this->search)($this->scene, $question, sprintf('2026-11-09 10:%02d', $i * 5), "Věta {$i}.");
    }
    $model = ($this->search)($this->scene, 'Otázka šest', '2026-11-09 10:30');
    $system = ($this->system)($model);

    expect($system)->not->toContain('Otázka jedna')->and($system)->toContain('Otázka dvě')->toContain('Otázka pět')
        ->and(strpos($system, 'Otázka dvě'))->toBeLessThan(strpos($system, 'Otázka pět'));
});

it('zrušené hledání ve vlákně není', function () {
    TimeTravel::to($this, '2026-11-09 10:00');
    DrawerSearches::cancel(DrawerSearches::ask($this->scene, 'Zrušená otázka'));
    $model = ($this->search)($this->scene, 'Kolik mám Novákových?', '2026-11-09 10:05');

    expect(($this->system)($model))->not->toContain('Zrušená otázka')->not->toContain('"history"');
});

it('kolega z téže firmy ani tentýž řemeslník v jiné firmě nic z cizího hledání nedostanou', function () {
    [$other] = RecordTools::otherCompany($this->scene);
    TimeTravel::to($this, '2026-11-09 10:00');
    ($this->search)($this->scene, 'Soukromá otázka', '2026-11-09 10:00', 'Soukromá věta.');
    $colleague = new Appointments($this->scene->company, Proposals::tradesman($this->scene->company), $this->scene->customerId, $this->scene->jobId);

    foreach ([$colleague, $other] as $asker) {
        $model = ($this->search)($asker, 'Kolik mám Novákových?', '2026-11-09 10:05');
        expect(($this->system)($model))->not->toContain('Soukromá')->not->toContain('"history"')
            ->and(ToolMemories::replayed($model))->toBeFalse();
    }
});

it('rozhovor řemeslníka a hledání si výsledky nepřenášejí: ani z rozhovoru do hledání, ani zpět', function () {
    ToolMemories::say($this->scene, 'Najdi Nováky.', Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['people']]));
    $search = ($this->search)($this->scene, 'Kolik mám Novákových?', '2026-11-09 10:05');
    TimeTravel::to($this, '2026-11-09 10:10');
    $conversation = ToolMemories::say($this->scene, 'A co zakázky?', Reply::withText('Hotovo.'));

    expect(ToolMemories::replayed($search))->toBeFalse()
        ->and(($this->system)($search))->not->toContain('Najdi Nováky.')
        // Rozhovor má jen vlastní záznam, ne výsledek hledání z lišty.
        ->and(preg_match_all('/^\[[^\]\n]+\] search_records/m', ToolMemories::system($conversation)))->toBe(1);
});

it('po „zapomeň“ se výsledky nepřehrají, věty dřívějších odpovědí v okně zůstávají jako historie rozhovoru', function () {
    ($this->search)($this->scene, 'Kolik mám Novákových?', '2026-11-09 10:00');
    expect(app(ToolMemoryErasure::class)->company($this->scene->company->id))->toBeGreaterThan(0);

    $model = ($this->search)($this->scene, 'A ten druhý?', '2026-11-09 10:05');

    expect(ToolMemories::replayed($model))->toBeFalse()
        ->and(($this->system)($model))->toContain('Nováky máš tři.');
});

it('neúspěšné hledání ve vlákně není: zkus to jinak nic nesděluje', function () {
    TimeTravel::to($this, '2026-11-09 10:00');
    $failed = DrawerSearches::ask($this->scene, 'Neúspěšná otázka');
    DB::connection(Connections::OWNER)->table('drawer_searches')->where('id', $failed)->update(['state' => 'failed']);
    $model = ($this->search)($this->scene, 'Kolik mám Novákových?', '2026-11-09 10:05');

    expect(($this->system)($model))->not->toContain('Neúspěšná otázka')->not->toContain('"history"');
});
