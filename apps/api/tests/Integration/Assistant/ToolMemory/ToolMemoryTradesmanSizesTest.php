<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\Tools\DaySchedule\DayScheduleTool;
use App\Domain\Assistant\Tools\FreeTime\FreeTimeTool;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\ListCalendarEntries\ListCalendarEntriesTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\MonthSchedule\MonthScheduleTool;
use App\Domain\Assistant\Tools\ReversePayment\ReversePaymentTool;
use App\Domain\Assistant\Tools\SearchBusinessRegister\SearchBusinessRegisterTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\Visits\VisitsTool;
use App\Domain\Assistant\Tools\WeekSchedule\WeekScheduleTool;
use App\Domain\Company\Company;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\Businesses;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Velikosti běžných výsledků řemeslníka proti stropům paměti nástrojů (#1715, rodič #1492). Firma s 25 zakázkami (osm s termíny),
 * dvanácti termíny v týdnu a osmnácti v měsíci, fakturami, platbami a 22 náklady; texty jsou realisticky dlouhé (názvy
 * zakázek kolem 60 znaků, adresy kolem 55, popisy nákladů kolem 140). Bára zavolá čtecí nástroje a test porovná délku
 * uloženého výsledku (tu samou, kterou počítá `ToolMemoryBlock`) se stropem režimu z `TurnModes`. Hlídá, že běžný výsledek
 * se vejde, takže ho Bára v další zprávě nemusí číst znovu; co je opravdu velké, dostane značku. „Teď“ je pondělí
 * 23. 11. 2026 10:00, druhá zpráva přijde v 10:04.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | týden a měsíc kalendáře, volný čas, hledání, údaje z registru, výpis plateb | výsledek se vejde do stropu jednoho výsledku |
 * | výchozí stránka (20 řádků) zakázek a nákladů s realisticky dlouhými texty | vejde se s rezervou aspoň 15 % |
 * | výpis zakázek v první zprávě, detail zakázky ve druhé | `get_record` s adresou z paměti, bez nového výpisu |
 * | pět velkých výsledků dohromady přes strop bloku | nejnovější čtyři celé, nejstarší značka |
 * | výpis nákladů s popisem a názvem zakázky po 200 znacích (nejvíc, co `RecordCost` pustí) | značka, ne uříznutý JSON |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-02 10:00');
    TradesmanTurns::install();
    $scene = Appointments::scene();
    Turns::drainEvents();
    // Realisticky dlouhé texty: názvy zakázek kolem 60 znaků, adresy kolem 55, popisy nákladů kolem 140.
    $names = ['Adam Novák', 'Bedřich Horák', 'Cyril Svoboda', 'Dana Králová', 'Eva Procházková', 'František Dvořák', 'Gabriela Marková', 'Hana Veselá'];
    $customers = [];
    foreach ($names as $i => $name) {
        $person = People::create($scene->company, $name, '+42077700000'.$i);
        $customers[] = new Appointments($scene->company, $scene->workerId, $person, Jobs::create($scene->company, $person, sizesJobTitle($i), sizesJobAddress($i)));
    }
    // Další zakázky, ať má výchozí stránka výpisu (20 řádků) co ukázat.
    foreach (range(1, 16) as $n) {
        Jobs::create($scene->company, People::create($scene->company, "Zákazník Příjmení{$n}", sprintf('+420602%06d', $n)), sizesJobTitle($n + 8), sizesJobAddress($n + 8));
    }
    // Tři dřívější návštěvy u dvou zákazníků (do `list_visits`), pak týden a měsíc dopředu.
    foreach ([3, 4, 5] as $day) {
        $customers[0]->agreed(Appointments::slot("2026-11-0{$day} 08:00"));
        $customers[1]->agreed(Appointments::slot('2026-11-1'.($day - 3).' 10:00'));
    }
    TimeTravel::to($this, '2026-11-23 10:00');
    foreach (['2026-11-23 13:00', '2026-11-23 15:00', '2026-11-24 08:00', '2026-11-24 10:00', '2026-11-25 09:00', '2026-11-25 13:00', '2026-11-26 08:00', '2026-11-26 11:00', '2026-11-27 09:00', '2026-11-27 14:00', '2026-11-30 08:00', '2026-12-02 10:00'] as $i => $slot) {
        $customers[$i % 8]->agreed(Appointments::slot($slot));
    }
    $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-25 16:00+01,2026-11-25 17:00+01)']);
    $documents = [];
    foreach ([0, 1, 2, 3] as $i) {
        $documents[$i] = DocumentDrafts::create($scene->company, job: $customers[$i]->jobId);
        expect(CompanyActions::run($scene->company, new IssueDocumentContent($documents[$i], lumpSum: 237500 + $i * 11000))->ok())->toBeTrue();
    }
    foreach ([[0, 100000], [0, 50000], [1, 100000]] as [$i, $amount]) {
        CompanyActions::run($scene->company, new RecordManualPayment($documents[$i], $amount), actor: $scene->tradesman());
    }
    foreach (range(1, 22) as $n) {
        $description = sprintf('%s: %s, doklad č. %d, nákup na zakázku, platba kartou, DPH 21 %%, převzal řemeslník osobně', ['Hornbach Praha-Zličín', 'Bauhaus Brno-Černovice', 'OBI Plzeň-Lobzy', 'Stavmat Hradec Králové'][$n % 4], ['lišty, lepidlo a silikon na obklady', 'vinyl 20 m2 a podložka pod plovoucí podlahu', 'šrouby, hmoždinky a pěna', 'cement, písek a penetrace na podklad'][$n % 4], 4400 + $n);
        $cost = CompanyActions::run($scene->company, new RecordCost(CostOrigin::Spoken, null, $customers[$n % 8]->jobId, null, '2026-11-'.str_pad((string) (($n % 20) + 1), 2, '0', STR_PAD_LEFT), 10000 + $n * 7770, 'CZK', null, [], $description), actor: $scene->tradesman());
        expect($cost->ok())->toBeTrue((string) $cost->reason);
    }
    Businesses::fake()->add(Businesses::prague());
    $this->scene = $scene;
    $this->policy = app(TurnModes::class)->of(AssistantMode::Tradesman)->toolMemory();
});

afterEach(fn () => Turns::repairInserts());

/** Dlouhý název zakázky `$n` (kolem 60 znaků). */
function sizesJobTitle(int $n): string
{
    return sprintf('%s, panelový dům, %d. patro, byt č. %d', ['Rekonstrukce koupelny a výměna rozvodů vody', 'Pokládka vinylu v obýváku a na chodbě', 'Výměna oken a parapetů včetně omítek', 'Kuchyň na míru: demontáž a montáž linky'][$n % 4], $n % 9 + 1, 10 + $n);
}

/** Dlouhá adresa zakázky `$n` (kolem 55 znaků). */
function sizesJobAddress(int $n): string
{
    return sprintf('%s %d/%d, %d00 0%d %s', ['Střešovická třída', 'Evropská', 'Nádražní náměstí', 'Hradecká'][$n % 4], 100 + $n, 3 + $n % 7, 1 + $n % 9, $n % 9, ['Praha 6 - Dejvice', 'Plzeň - Lobzy', 'Hradec Králové', 'Brno - Černovice'][$n % 4]);
}

/** Jedna zpráva řemeslníka v čase `$at`, ve které Bára zavolá `$calls` ([nástroj, vstup]); vrátí záznamy paměti firmy. */
function sizesAsk(object $test, array $calls, string $at = '2026-11-23 10:00'): array
{
    TimeTravel::to($test, $at);
    $replies = [];
    foreach (array_values($calls) as $n => [$tool, $input]) {
        $replies[] = Reply::withToolCall($tool, $input, id: "call_{$n}");
    }
    ToolMemories::say($test->scene, 'Podívej se mi na to.', ...$replies);

    return ToolMemories::records($test->scene->company);
}

/** Výsledek výpisu `list_records` v bloku paměti promptu jako pole. */
function sizesRemembered(Prompt $prompt, string $tool): array
{
    return json_decode(ToolMemories::remembered($prompt, $tool)['result'], true, flags: JSON_THROW_ON_ERROR)['body'];
}

const SIZES_COSTS = [ListRecordsTool::NAME, ['kind' => 'costs']];

const SIZES_JOBS = [ListRecordsTool::NAME, ['kind' => 'jobs']];

const SIZES_WEEK = [WeekScheduleTool::NAME, ['date' => '2026-11-23']];

const SIZES_MONTH = [MonthScheduleTool::NAME, ['month' => '2026-11']];

it('běžné čtení kalendáře, šuplíku a plateb se vejde do stropu jednoho výsledku, výpisy s rezervou 15 %', function () {
    sizesAsk($this, [[DayScheduleTool::NAME, ['date' => '2026-11-24']], SIZES_WEEK, SIZES_MONTH, [FreeTimeTool::NAME, ['from' => '2026-11-23', 'to' => '2026-11-27']], [ListCalendarEntriesTool::NAME, ['from' => '2026-11-23', 'to' => '2026-11-29']]], '2026-11-23 10:00');
    sizesAsk($this, [[VisitsTool::NAME, ['name' => 'Adam Novák']], [SearchRecordsTool::NAME, ['query' => 'Novák']], [SearchBusinessRegisterTool::NAME, ['ico' => '08812349']], SIZES_COSTS, SIZES_JOBS], '2026-11-23 10:02');
    // Platba k zakázce, kterou Bára našla hledáním v dřívější zprávě: `job_id` bere z paměti.
    sizesAsk($this, [], '2026-11-23 10:04');
    ToolMemories::say($this->scene, 'Horák nezaplatil.', function (Prompt $prompt): Reply {
        $adam = array_values(array_filter(sizesRemembered($prompt, SearchRecordsTool::NAME)['items'], fn (array $row) => $row['kind'] === 'jobs' && str_contains($row['subtitle'], 'Adam Novák')))[0];

        return Reply::withToolCall(ReversePaymentTool::NAME, ['job_id' => substr($adam['address'], strlen('jobs/')), 'document_number' => null, 'payment_id' => null]);
    });
    $records = ToolMemories::records($this->scene->company);

    expect(array_column($records, 'tool_name'))->toContain(DayScheduleTool::NAME, WeekScheduleTool::NAME, MonthScheduleTool::NAME, FreeTimeTool::NAME, VisitsTool::NAME, SearchRecordsTool::NAME, ReversePaymentTool::NAME);
    foreach ($records as $record) {
        expect(mb_strlen($record->result))->toBeLessThanOrEqual($this->policy->resultChars, "{$record->tool_name} má {$record->result}");
        // Výchozí stránka (20 řádků) zakázek i nákladů se vejde s rezervou aspoň 15 %: delší texty ji nepřevrátí na značku.
        if ($record->tool_name === ListRecordsTool::NAME) {
            expect(substr_count($record->result, '"date"'))->toBe(20)
                ->and(mb_strlen($record->result))->toBeLessThanOrEqual((int) ($this->policy->resultChars * 0.85));
        }
    }
});

it('výpis zakázek a pak detail zakázky ve druhé zprávě: get_record s adresou řádku z paměti, bez nového výpisu', function () {
    sizesAsk($this, [SIZES_JOBS]);
    TimeTravel::to($this, '2026-11-23 10:04');
    $title = null;

    $model = ToolMemories::say($this->scene, 'Ukaž tu druhou.', function (Prompt $prompt) use (&$title): Reply {
        $row = sizesRemembered($prompt, ListRecordsTool::NAME)['items'][1];
        $title = $row['title'];

        return Reply::withToolCall(GetRecordTool::NAME, ['address' => $row['address']]);
    });
    $records = ToolMemories::records($this->scene->company);

    expect(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(array_column($records, 'tool_name'))->toBe([ListRecordsTool::NAME, GetRecordTool::NAME])
        ->and(array_last($records)->result)->toContain($title)
        ->and(mb_strlen(array_last($records)->result))->toBeLessThanOrEqual($this->policy->resultChars);
});

it('velké výsledky dohromady přes strop bloku: novější zůstanou celé, co se nevejde, je značka', function () {
    sizesAsk($this, [SIZES_COSTS], '2026-11-23 10:00');
    sizesAsk($this, [SIZES_JOBS], '2026-11-23 10:01');
    sizesAsk($this, [SIZES_MONTH], '2026-11-23 10:02');
    sizesAsk($this, [[ListRecordsTool::NAME, ['kind' => 'people']]], '2026-11-23 10:03');
    $records = sizesAsk($this, [SIZES_WEEK], '2026-11-23 10:04');
    $timezone = CompanyContext::run($this->scene->company->id, fn () => Company::current()->timezone);

    $block = (string) ToolMemoryBlock::of($records, $this->policy, $timezone)?->text;

    // Pět výsledků dohromady přesáhne blok s velkou rezervou (i po zkrácení řádků výpisů): nejstarší (náklady) je značka,
    // čtyři novější jsou celé.
    expect(array_sum(array_map(fn ($record) => mb_strlen($record->result), $records)))->toBeGreaterThan($this->policy->totalChars + 2000)
        ->and(mb_strlen($block))->toBeLessThanOrEqual($this->policy->totalChars)
        ->and($block)->toContain($records[1]->result, $records[2]->result, $records[3]->result, $records[4]->result)
        ->and($block)->not->toContain($records[0]->result)
        ->and($block)->toContain("list_records {\"kind\":\"costs\"}\n→ ".ToolMemoryBlock::MARKER);
});

it('výpis nákladů s popisem i názvem zakázky po 200 znacích je nad stropem jednoho výsledku: značka, ne uříznutý JSON', function () {
    $job = Jobs::create($this->scene->company, People::create($this->scene->company, 'Zdeněk Dlouhý', '+420608000111'), str_pad('Nejdelší možný název zakázky: ', 200, 'y'), sizesJobAddress(1));
    foreach (range(1, 20) as $n) {
        $cost = CompanyActions::run($this->scene->company, new RecordCost(CostOrigin::Spoken, null, $job, null, '2026-11-22', 5000 + $n, 'CZK', null, [], str_pad("Nejdelší možný popis nákladu číslo {$n}: ", RecordCost::DESCRIPTION_LIMIT, 'x')), actor: $this->scene->tradesman());
        expect($cost->ok())->toBeTrue((string) $cost->reason);
    }
    $timezone = CompanyContext::run($this->scene->company->id, fn () => Company::current()->timezone);
    $record = array_last(sizesAsk($this, [SIZES_COSTS]));

    $block = (string) ToolMemoryBlock::of([$record], $this->policy, $timezone)?->text;

    expect(mb_strlen($record->result))->toBeGreaterThan($this->policy->resultChars)
        ->and($block)->toContain(ToolMemoryBlock::MARKER)->not->toContain('"source":"list_records"');
});
