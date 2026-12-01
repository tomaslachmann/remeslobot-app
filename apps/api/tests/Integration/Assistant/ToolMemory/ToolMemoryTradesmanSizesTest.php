<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\Tools\DaySchedule\DayScheduleTool;
use App\Domain\Assistant\Tools\FreeTime\FreeTimeTool;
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
use Tests\Support\Assistant\BlindFake\BlindFake;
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
 * Velikosti běžných výsledků řemeslníka proti stropům paměti nástrojů (#1715, rodič #1492). Firma s 24 zakázkami (osm s termíny),
 * dvanácti termíny v týdnu a osmnácti v měsíci, fakturami, platbami a náklady; Bára zavolá čtecí nástroje a test
 * porovná délku uloženého výsledku (tu samou, kterou počítá `ToolMemoryBlock`) se stropem režimu. Hlídá, že běžný
 * výsledek se vejde, takže ho Bára v další zprávě nemusí číst znovu; co je opravdu velké, dostane značku.
 * „Teď“ je pondělí 23. 11. 2026 10:00.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | týden a měsíc kalendáře, volný čas, výchozí stránka (20 řádků) zakázek a nákladů, hledání, výpis plateb, údaje z registru | výsledek se vejde do stropu jednoho výsledku |
 * | výpis větší než strop jednoho výsledku | značka |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-02 10:00');
    TradesmanTurns::install();
    $scene = Appointments::scene();
    Turns::drainEvents();
    $names = ['Adam Novák', 'Bedřich Horák', 'Cyril Svoboda', 'Dana Králová', 'Eva Procházková', 'František Dvořák', 'Gabriela Marková', 'Hana Veselá'];
    $titles = ['Kotel Dejvice', 'Koupelna Břevnov', 'Pokládka vinylu Střešovice', 'Kuchyň Vinohrady', 'Rekonstrukce schodiště', 'Podlaha v obýváku', 'Výměna oken', 'Malování bytu'];
    $places = ['Dejvická 5, Praha 6', 'Evropská 120, Praha 6', 'Střešovická 33, Praha 6', 'Vinohradská 210, Praha 3', 'Husova 7, Brno', 'Lipová 4, Praha', 'Topolová 9, Hradec Králové', 'Nádražní 12, Plzeň'];
    $customers = [];
    foreach ($names as $i => $name) {
        $person = People::create($scene->company, $name, '+42077700000'.$i);
        $customers[] = new Appointments($scene->company, $scene->workerId, $person, Jobs::create($scene->company, $person, $titles[$i], $places[$i]));
    }
    // Další zakázky, ať má výchozí stránka výpisu (20 řádků) co ukázat.
    foreach (range(1, 16) as $n) {
        Jobs::create($scene->company, People::create($scene->company, "Zákazník Příjmení{$n}", sprintf('+420602%06d', $n)), "Zakázka číslo {$n}: rekonstrukce koupelny", "Ulice {$n}, Praha {$n}");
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
    foreach (array_merge(array_map(fn (int $n) => [10000 + $n * 777, "Materiál na zakázku číslo {$n}"], range(1, 16)), [[124990, 'Hornbach lišty a lepidlo'], [85050, 'Bauhaus vinyl 20 m2'], [32000, 'OBI šrouby a hmoždinky'], [18990, 'Makro rukavice'], [245000, 'Stavmat cement a písek'], [91000, 'Benzina nafta']]) as $i => [$total, $description]) {
        $cost = CompanyActions::run($scene->company, new RecordCost(CostOrigin::Spoken, null, $customers[$i % 8]->jobId, null, '2026-11-'.str_pad((string) (($i % 20) + 1), 2, '0', STR_PAD_LEFT), $total, 'CZK', null, [], $description), actor: $scene->tradesman());
        expect($cost->ok())->toBeTrue((string) $cost->reason);
    }
    Businesses::fake()->add(Businesses::prague());
    BlindFake::knows($customers[0]->jobId, 'zakázka z přípravy testu; Bára by ji měla z hledání, test měří jen velikost výsledků');
    $this->scene = $scene;
    $this->job = $customers[0]->jobId;
});

afterEach(fn () => Turns::repairInserts());

/** Jedna zpráva řemeslníka, ve které Bára zavolá `$calls` (jméno nástroje => vstup); vrátí záznamy paměti ve stejném pořadí. */
function sizesAsk(object $test, array $calls): array
{
    $replies = [];
    foreach (array_values($calls) as $n => [$tool, $input]) {
        $replies[] = Reply::withToolCall($tool, $input, id: "call_{$n}");
    }
    ToolMemories::say($test->scene, 'Podívej se mi na to.', ...$replies);

    return ToolMemories::records($test->scene->company);
}

it('běžné čtení kalendáře, šuplíku a plateb se vejde do stropu jednoho výsledku', function () {
    sizesAsk($this, [[DayScheduleTool::NAME, ['date' => '2026-11-24']], [WeekScheduleTool::NAME, ['date' => '2026-11-23']], [MonthScheduleTool::NAME, ['month' => '2026-11']], [FreeTimeTool::NAME, ['from' => '2026-11-23', 'to' => '2026-11-27']], [ListCalendarEntriesTool::NAME, ['from' => '2026-11-23', 'to' => '2026-11-29']]]);
    $policy = app(TurnModes::class)->of(AssistantMode::Tradesman)->toolMemory();
    $records = sizesAsk($this, [[VisitsTool::NAME, ['name' => 'Adam Novák']], [SearchRecordsTool::NAME, ['query' => 'Novák']], [SearchBusinessRegisterTool::NAME, ['ico' => '08812349']], [ReversePaymentTool::NAME, ['job_id' => $this->job, 'document_number' => null, 'payment_id' => null]], [ListRecordsTool::NAME, ['kind' => 'costs']], [ListRecordsTool::NAME, ['kind' => 'jobs']]]);
    $tools = array_column($records, 'tool_name');
    // Výchozí stránka výpisu zakázek i nákladů je plných 20 řádků (měření v PR: 7 172 a 8 146 znaků).
    $pages = array_values(array_filter($records, fn ($record) => $record->tool_name === ListRecordsTool::NAME));
    expect(array_map(fn ($record) => substr_count($record->result, '"date"'), $pages))->toBe([20, 20]);

    expect($tools)->toContain(DayScheduleTool::NAME, WeekScheduleTool::NAME, MonthScheduleTool::NAME, FreeTimeTool::NAME, VisitsTool::NAME, SearchRecordsTool::NAME, ListRecordsTool::NAME);
    foreach ($records as $record) {
        expect(mb_strlen($record->result))->toBeLessThanOrEqual($policy->resultChars, "{$record->tool_name} má {$record->result}");
    }
});

it('výpis nad strop jednoho výsledku dostane značku, ne uříznutý JSON', function () {
    $policy = app(TurnModes::class)->of(AssistantMode::Tradesman)->toolMemory();
    $timezone = CompanyContext::run($this->scene->company->id, fn () => Company::current()->timezone);
    [$record] = sizesAsk($this, [[ListRecordsTool::NAME, ['kind' => 'jobs']]]);
    $record->result = str_repeat($record->result, (int) ceil($policy->resultChars / mb_strlen($record->result)) + 1);

    $block = (string) ToolMemoryBlock::of([$record], $policy, $timezone);

    expect($block)->toContain(ToolMemoryBlock::MARKER)->not->toContain('"source":"list_records"');
});
