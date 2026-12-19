<?php

use App\Domain\Actions\Actor;
use App\Domain\Costs\Actions\AttachCostReceipt;
use App\Domain\Costs\Actions\CancelCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Jobs\Finances\JobWorkBalance;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReceiptTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Documents\GoldenTotals;
use Tests\Support\Jobs;
use Tests\Support\PriceList;

/*
 * „Kolik zbývá na práci“ (#1467, story #65 UC-7): vyfakturováno minus náklady zakázky, jediná definice, kterou čte
 * nástroj Báry i detail zakázky. Základ rozhodl zakladatel 24. 11. 2026: plátce DPH bez DPH, neplátce celkem. Částky
 * v haléřích. Každý uživatel firmy je zatím vlastník, role se tu nerozlišují.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | faktura 15 130 Kč, náklady 3 234,50 Kč (neplátce) | zbývá 11 895,50 Kč, základ celkem |
 * | zakázka bez faktury (jen koncept) | zbývá záporné náklady, příznak „nic nevyfakturováno“ |
 * | zakázka bez nákladů | zbývá vyfakturované |
 * | dobropis k faktuře | vyfakturované je o dobropis menší |
 * | plátce: faktura bez DPH 7 000 Kč, náklady z věty celé, účtenka bez DPH, účtenka bez zapsaného DPH | základ bez DPH; účtenka bez DPH je neúplnost |
 * | nejasná částka, cizí měna, zrušený náklad, režie, náklad jiné zakázky | do rozdílu nevstoupí; nejasná je neúplnost, cizí měna zvlášť |
 * | faktura celá dobropisovaná | vyfakturováno 0 Kč, ale „nic nevyfakturováno“ není (doklad existuje) |
 * | plátce: dobropis, náklad z věty s připojenou fotkou bez DPH | základ dobropisu záporný; náklad bez základu je neúplnost |
 * | náklad v cizí měně s nejasnou částkou, nejasná měna | neúplnost, v cizí měně není „0 EUR“ |
 * | stejné náklady jako v `get_total` | neplátce: shodný součet |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->turns = ReceiptTurns::install();
    $this->scene = $this->turns->scene;
    $this->company = $this->scene->company;
    $this->owner = Actor::assistantFor($this->company->id, $this->scene->workerId);
    $this->spoken = fn (int $total, ?string $job = null, string $what = 'náklad') => CompanyActions::string(CompanyActions::run($this->company, new RecordCost(
        CostOrigin::Spoken, null, $job ?? $this->scene->jobId, null, null, $total, 'CZK', null, [], $what,
    ), actor: $this->scene->tradesman())->data['cost_id'] ?? null, 'Náklad z věty se nezapsal.');
    $this->receipt = fn (string $name, ?int $total, ?string $currency = 'CZK', ?int $vat = null, array $unclear = [], bool $job = true) => CompanyActions::string(CompanyActions::run($this->company, new RecordCost(
        CostOrigin::ReceiptPhoto, $this->turns->png($name), $job ? $this->scene->jobId : null, $name, '2026-11-20', $total, $currency, $vat, $unclear,
    ), actor: $this->scene->tradesman())->data['cost_id'] ?? null, 'Účtenka se nezapsala.');
    $this->invoice = function (array $input = CreditNotes::INVOICE): string {
        $id = DocumentDrafts::create($this->company, job: $this->scene->jobId);
        GoldenDocuments::billedBuyer($this->company, $id);
        GoldenDocuments::issue($this->company, $id, $input);

        return $id;
    };
    $this->balance = fn (?string $job = null): JobWorkBalance => CompanyContext::run($this->company->id, fn () => JobWorkBalance::of($this->owner, $job ?? $this->scene->jobId));
});

afterEach(fn () => Turns::repairInserts());

it('neplátce: vyfakturováno minus náklady z celkových částek, vyslovitelné a bez neúplnosti', function () {
    ($this->invoice)();
    ($this->spoken)(200000, what: 'cesta');
    ($this->receipt)('Hornbach', 123450, vat: 21450);

    $balance = ($this->balance)();

    expect($balance->remaining())->toBe(1189550)
        ->and($balance->spoken())->toBe([
            'basis' => 'with_vat', 'invoiced' => '15 130 Kč', 'costs' => '3 234,50 Kč', 'remaining' => '11 895,50 Kč',
            'nothing_invoiced' => false, 'complete' => true, 'gaps' => [], 'other_currencies' => [],
        ]);
});

it('stejné náklady, jaké sečte get_total nad nákladi zakázky (jedna definice)', function () {
    ($this->invoice)();
    ($this->spoken)(200000);
    ($this->receipt)('Hornbach', 123450);
    ($this->spoken)(5000, what: 'cizí zakázka', job: Jobs::create($this->company, $this->scene->customerId, 'Jiná zakázka'));

    $spent = CompanyContext::run($this->company->id, fn () => app(RecordKinds::class)->total('costs', 'spent', ['job_id' => $this->scene->jobId], $this->owner)->value);

    expect(($this->balance)()->costs)->toBe($spent)->toBe(323450);
});

it('zakázka jen s konceptem faktury nemá nic vyfakturováno: zbývá záporné náklady a příznak', function () {
    DocumentDrafts::create($this->company, job: $this->scene->jobId);
    ($this->spoken)(1140000, what: 'materiál');

    $balance = ($this->balance)();

    expect($balance->nothingInvoiced())->toBeTrue()
        ->and($balance->remaining())->toBe(-1140000)
        ->and($balance->spoken())->toMatchArray(['invoiced' => '0 Kč', 'costs' => '11 400 Kč', 'remaining' => '-11 400 Kč', 'nothing_invoiced' => true, 'complete' => true]);
});

it('zakázka bez nákladů: zbývá celé vyfakturované', function () {
    ($this->invoice)();

    expect(($this->balance)()->spoken())->toMatchArray(['invoiced' => '15 130 Kč', 'costs' => '0 Kč', 'remaining' => '15 130 Kč', 'nothing_invoiced' => false]);
});

it('dobropis vyfakturované snižuje', function () {
    $invoice = ($this->invoice)();
    expect(CreditNotes::issue($this->company, $invoice, [CreditNotes::quantity(2, '1')], -65000)->ok())->toBeTrue();

    expect(($this->balance)()->spoken())->toMatchArray(['invoiced' => '14 480 Kč', 'remaining' => '14 480 Kč']);
});

it('faktura celá dobropisovaná: vyfakturováno nula, ale nic nevyfakturováno není', function () {
    $invoice = ($this->invoice)();
    expect(CreditNotes::issue($this->company, $invoice, [CreditNotes::quantity(1, '1'), CreditNotes::quantity(2, '8')], -1513000)->ok())->toBeTrue();

    $balance = ($this->balance)();

    expect($balance->nothingInvoiced())->toBeFalse()
        ->and($balance->spoken())->toMatchArray(['invoiced' => '0 Kč', 'remaining' => '0 Kč', 'nothing_invoiced' => false]);
});

it('plátce DPH: dobropis snižuje základ; náklad z věty s připojenou fotkou bez DPH je neúplnost jako účtenka', function () {
    PriceList::vatPayer($this->company, true);
    $invoice = ($this->invoice)(GoldenTotals::all()['payer-net']['input']);
    expect(CreditNotes::issue($this->company, $invoice, [CreditNotes::quantity(1, '2')], -84700)->ok())->toBeTrue();
    $cost = ($this->spoken)(100000, what: 'tmel');
    expect(CompanyActions::run($this->company, new AttachCostReceipt($cost, $this->turns->png('tmel'), 100000, 'CZK', 100000, 'CZK'), actor: $this->scene->tradesman())->ok())->toBeTrue();

    expect(($this->balance)()->spoken())->toMatchArray([
        'basis' => 'without_vat', 'invoiced' => '6 300 Kč', 'costs' => '1 000 Kč', 'complete' => false, 'gaps' => ['costs_without_vat_base' => 1],
    ]);
});

it('nejasná částka v cizí měně a nejasná měna jsou neúplnost, cizí měna bez jisté částky se neuvede jako nula', function () {
    ($this->invoice)();
    ($this->receipt)('Baumarkt', null, 'EUR', unclear: ['total']);
    ($this->receipt)('Neznámá měna', 5000, null, unclear: ['currency']);

    expect(($this->balance)()->spoken())->toMatchArray([
        'costs' => '0 Kč', 'complete' => false, 'gaps' => ['unclear_costs' => 2], 'other_currencies' => [],
    ]);

    ($this->receipt)('Hornbach EUR', 4000, 'EUR');

    expect(($this->balance)()->spoken())->toMatchArray([
        'complete' => false, 'gaps' => ['unclear_costs' => 2], 'other_currencies' => [['currency' => 'EUR', 'costs' => '40 EUR', 'count' => 1]],
    ]);
});

it('plátce DPH: základy bez DPH; účtenka bez zapsaného DPH vstoupí celá a je neúplnost, náklad z věty celý', function () {
    DocumentDrafts::create($this->company, job: $this->scene->jobId);
    PriceList::vatPayer($this->company, true);
    ($this->invoice)(GoldenTotals::all()['payer-net']['input']);
    ($this->spoken)(100000, what: 'tmel');
    ($this->receipt)('Hornbach', 121000, vat: 21000);
    ($this->receipt)('Baumax', 50000);

    $balance = ($this->balance)();

    expect($balance->spoken())->toBe([
        'basis' => 'without_vat', 'invoiced' => '7 000 Kč', 'costs' => '2 500 Kč', 'remaining' => '4 500 Kč',
        'nothing_invoiced' => false, 'complete' => false, 'gaps' => ['costs_without_vat_base' => 1], 'other_currencies' => [],
    ]);
});

it('do rozdílu nevstoupí nejasná částka, cizí měna, zrušený náklad, režie ani náklad jiné zakázky; nejasná je neúplnost, cizí měna zvlášť', function () {
    ($this->invoice)();
    ($this->spoken)(100000, what: 'platný');
    $cancelled = ($this->spoken)(900000, what: 'omyl');
    expect(CompanyActions::run($this->company, new CancelCost($cancelled), actor: $this->scene->tradesman())->ok())->toBeTrue();
    ($this->receipt)('OBI', null, unclear: ['total']);
    ($this->receipt)('Baumarkt', 4000, 'EUR');
    ($this->receipt)('Režie', 77700, job: false);
    ($this->spoken)(55500, Jobs::create($this->company, $this->scene->customerId, 'Jiná zakázka'));

    expect(($this->balance)()->spoken())->toBe([
        'basis' => 'with_vat', 'invoiced' => '15 130 Kč', 'costs' => '1 000 Kč', 'remaining' => '14 130 Kč',
        'nothing_invoiced' => false, 'complete' => false, 'gaps' => ['unclear_costs' => 1],
        'other_currencies' => [['currency' => 'EUR', 'costs' => '40 EUR', 'count' => 1]],
    ]);
});

it('faktura jiné zakázky a jiné firmy se nepočítá', function () {
    $other = Appointments::scene();
    $foreign = DocumentDrafts::create($other->company, job: $other->jobId);
    GoldenDocuments::billedBuyer($other->company, $foreign);
    GoldenDocuments::issue($other->company, $foreign, CreditNotes::INVOICE);
    ($this->invoice)();

    expect(($this->balance)()->invoiced)->toBe(1513000)
        ->and(($this->balance)($other->jobId)->invoiced)->toBe(0);
});

it('kdo není vlastník firmy, součet nedostane', function () {
    expect(fn () => CompanyContext::run($this->company->id, fn () => JobWorkBalance::of(Actor::system($this->company->id), $this->scene->jobId)))
        ->toThrow(LogicException::class);
});
