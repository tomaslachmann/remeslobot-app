<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ReadReceipt\ReadReceiptTool;
use App\Domain\Assistant\Tools\ReadReceipt\ReceiptLinesText;
use App\Domain\Assistant\Tools\ReadReceipt\ReceiptOutcomeText;
use App\Domain\Costs\Actions\CancelCost;
use App\Domain\Costs\Receipts\Lines\ReceiptLines;
use App\Domain\Costs\Receipts\Lines\ReceiptLinesVat;
use App\Domain\Costs\Receipts\ReceiptReader;
use App\Domain\Costs\Receipts\Receipts;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReceiptTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;

/*
 * Položky účtenky v rozhovoru (#1463) přes šev tahu s fake modelem: řemeslník chce položky už zapsané účtenky, Bára
 * zavolá `read_receipt` s `mode lines` a položky přečte další volání modelu. Výsledek nese položky s číslem (`item`,
 * ID drží server, #1465), nákupní ceny a množství jako hotový text a nejasné údaje. Náklad se nemění; podruhé se fotka nečte.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->turns = ReceiptTurns::install();
    // Řemeslník chce položky fotky `$file`; `$reading` je odpověď modelu, který je čte.
    $this->lines = fn (string $file, ?Reply $reading = null) => $this->turns->turn('Co je na té účtence za položky?', [
        Reply::withToolCall(ReadReceiptTool::NAME, ['file_id' => $file, 'mode' => ReceiptLines::MODE], id: 'call_lines'),
        ...($reading === null ? [] : [$reading]),
    ]);
    $this->lineIds = fn (): array => CompanyContext::run($this->turns->scene->company->id, fn () => DB::table('cost_receipt_lines')->orderBy('position')->pluck('id')->all());
});

afterEach(fn () => Turns::repairInserts());

/** Zapsané údaje nákladu, jak je výsledek položek nese za textem. */
function linesToolCost(ReceiptTurns $turns, string $cost): string
{
    return sprintf(ReceiptLinesText::COST, ReceiptOutcomeText::cost(app(Receipts::class)->cost($turns->scene->tradesman(), $cost)));
}

/** @param list<array<string, mixed>> $lines */
function linesToolReply(array $lines): Reply
{
    return Reply::withText(json_encode(['lines' => $lines], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
}

it('položky zapsané účtenky: Bára je dostane s číslem položky a nákupními cenami slovy, náklad se nezmění a podruhé se fotka nečte', function () {
    $file = $this->turns->png('polozky');
    $this->turns->read($file, $this->turns->receipt());
    $before = $this->turns->costs();
    $cost = $this->turns->costIds()[0];

    $model = ($this->lines)($file, linesToolReply([
        ['name' => 'Lepidlo Ceresit CM 11', 'quantity' => 2, 'unit' => 'package', 'unit_price' => 389.9, 'total' => 779.8],
        ['name' => 'Lišta', 'quantity' => 2.5, 'unit' => 'metre', 'unit_price' => null, 'total' => 250],
    ]));
    $again = ($this->lines)($file);

    [$first, $second] = ($this->lineIds)();
    $expected = sprintf(ReceiptLinesText::LINES, $cost, json_encode([
        ['item' => 1, 'name' => 'Lepidlo Ceresit CM 11', 'quantity' => '2', 'unit' => 'bal.', 'purchase_unit_price' => '389,90 Kč', 'purchase_total' => '779,80 Kč', 'purchase_vat' => ReceiptLinesVat::UNKNOWN],
        ['item' => 2, 'name' => 'Lišta', 'quantity' => '2,5', 'unit' => 'm', 'purchase_unit_price' => null, 'purchase_total' => '250 Kč', 'purchase_vat' => ReceiptLinesVat::UNKNOWN, 'unclear' => ['purchase_unit_price']],
    ], JSON_UNESCAPED_UNICODE)).ReceiptLinesText::UNCLEAR
        .sprintf(ReceiptLinesText::SUMMARY, '{"line_count":2,"lines_total":"1 029,80 Kč","matches_cost_total":false,"lines_total_under_cost":"204,70 Kč"}')
        .linesToolCost($this->turns, $cost);
    expect(ReplyTurns::results($model))->toBe([[$expected, false]])
        ->and($expected)->not->toContain($first)->and($expected)->not->toContain($second)
        ->and(array_column($model->prompts(), 'purpose'))->toContain(ReceiptReader::LINES_PURPOSE)
        ->and(ReplyTurns::results($again))->toBe([[$expected, false]])
        ->and(array_column($again->prompts(), 'purpose'))->not->toContain(ReceiptReader::LINES_PURPOSE)
        ->and($this->turns->costs())->toBe($before);
});

it('počet a součet položek spočítá kód: se slevou sedí s částkou nákladu, jinak rozdíl, bez ceny u položky jen kolik jich chybí', function (array $totals, string $summary) {
    $file = $this->turns->png('souhrn');
    $this->turns->read($file, $this->turns->receipt());

    $model = ($this->lines)($file, linesToolReply(array_map(fn (?float $total): array => ['name' => 'Položka', 'quantity' => null, 'unit' => null, 'unit_price' => null, 'total' => $total], $totals)));

    expect(ReplyTurns::results($model)[0][0] ?? '')->toContain(sprintf(ReceiptLinesText::SUMMARY, $summary));
})->with([
    'sleva jako záporná položka, součet sedí' => [[779.8, 554.7, -100.0], '{"line_count":3,"lines_total":"1 234,50 Kč","matches_cost_total":true}'],
    'součet vyšší než náklad' => [[1000.0, 334.5], '{"line_count":2,"lines_total":"1 334,50 Kč","matches_cost_total":false,"lines_total_over_cost":"100 Kč"}'],
    'u položky chybí cena celkem' => [[1000.0, null], '{"line_count":2,"lines_total":null,"lines_without_total":1}'],
]);

it('položky nepotřebují zakázku: s neznámým job_id je Bára stejně dostane', function () {
    $file = $this->turns->png('bez-zakazky');
    $this->turns->read($file, $this->turns->receipt());
    $invented = (string) Str::uuid7();
    BlindFake::knows($invented, 'vymyšlená zakázka je záměr testu');

    $model = $this->turns->turn('Co je na té účtence za položky?', [
        Reply::withToolCall(ReadReceiptTool::NAME, ['file_id' => $file, 'mode' => ReceiptLines::MODE, 'job_id' => $invented], id: 'call_lines'),
        linesToolReply([['name' => 'Lepidlo', 'quantity' => 1, 'unit' => 'package', 'unit_price' => 100, 'total' => 100]]),
    ]);

    expect(ReplyTurns::results($model)[0][0] ?? '')->toStartWith(sprintf(ReceiptLinesText::LINES, $this->turns->costIds()[0], ''))
        ->and(($this->lineIds)())->toHaveCount(1);
});

it('zrušený náklad: Bára ví, že je zrušený a jak ho obnovit, a má jeho částku jako oporu', function () {
    $file = $this->turns->png('zruseny');
    $this->turns->read($file, $this->turns->receipt());
    $cost = $this->turns->costIds()[0];
    CompanyActions::run($this->turns->scene->company, new CancelCost($cost), actor: $this->turns->scene->tradesman());

    $model = ($this->lines)($file);

    expect(ReplyTurns::results($model))->toBe([[sprintf(ReceiptLinesText::COST_CANCELLED, $cost).linesToolCost($this->turns, $cost), false]])
        ->and(linesToolCost($this->turns, $cost))->toContain('1 234,50 Kč')
        ->and(array_column($model->prompts(), 'purpose'))->not->toContain(ReceiptReader::LINES_PURPOSE);
});

it('fotka bez nákladu: položky nečte a Bára ví, že ji má nejdřív zapsat', function () {
    $file = $this->turns->png('volna');

    $model = ($this->lines)($file);

    expect(ReplyTurns::results($model))->toBe([[ReceiptLinesText::of(['status' => ReceiptLines::NOT_RECORDED])->text, false]])
        ->and(array_column($model->prompts(), 'purpose'))->not->toContain(ReceiptReader::LINES_PURPOSE)
        ->and($this->turns->costs())->toBe([]);
});

it('každý stav položek účtenky má pro model větu', function (string $status) {
    expect(ReceiptLinesText::of(['status' => $status, 'cost_id' => 'c', 'lines' => [], 'currency' => null])->text)->not->toBe('');
})->with([
    ...array_values(array_filter((new ReflectionClass(ReceiptLines::class))->getConstants(), fn (mixed $value, string $name): bool => is_string($value) && $name !== 'MODE', ARRAY_FILTER_USE_BOTH)),
    Receipts::COST_CANCELLED, Receipts::UNREADABLE, Receipts::UNSUPPORTED_IMAGE, Receipts::OWNER_REQUIRED,
]);
