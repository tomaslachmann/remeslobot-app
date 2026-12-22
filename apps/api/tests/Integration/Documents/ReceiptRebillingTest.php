<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\ProposeInvoice\SaidInvoiceLines;
use App\Domain\Company\Company;
use App\Domain\Costs\Actions\AttachCostReceipt;
use App\Domain\Costs\Actions\CancelCost;
use App\Domain\Costs\Actions\DetachCostReceipt;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\Actions\RecordReceiptLines;
use App\Domain\Costs\CostOrigin;
use App\Domain\Costs\Receipts\Lines\ReceiptLinesVat;
use App\Domain\Documents\CreditNotes\CreditNoteContent;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\Sources\BilledCosts;
use App\Domain\Documents\Drafts\Sources\DraftLineSources;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\DraftRevisions;
use Tests\Support\Documents\Issuing;
use Tests\Support\Files\FileFixtures;

/*
 * Přeúčtování po položkách a uvolnění dobropisem (#1465, rozhodnutí zakladatele 20. 12. 2026 doslova: „Ano, po
 * položkách (Doporučeno)“, „Ano, dobropis náklad uvolní (Doporučeno)“). Jedno pravidlo `BilledCosts` čte úprava
 * konceptu, zrušení nákladu i čtení nákladu pro Báru. Model položku účtenky vybírá číslem, ID dosadí server.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | různé položky téže účtenky na dvou fakturách téže zakázky | obě projdou |
 * | táž položka účtenky na druhé faktuře | `cost_already_billed`, výsledek řekne kde |
 * | celý náklad na jedné, jeho položka na druhé (i obráceně) | `cost_already_billed` |
 * | dobropis odečte přeúčtovanou položku celou | položka i náklad jsou volné: jdou přeúčtovat znovu i zrušit |
 * | částečný dobropis (sleva z položky) nebo dobropis jiné položky | přeúčtovaná zůstane |
 * | čtení nákladu | položky s číslem, nákupní cenou a tím, kde jsou přeúčtované |
 * | číslo položky bez nákladu / účtenka takovou položku nemá / položka odpojené fotky | `invalid_line_source` s pořadím položky |
 * | číslo položky, které číslem není („x“, true, 2,5) | `invalid_line_source`, nikdy celý náklad; 2.0 a „2“ jsou položka 2 |
 * | číslo položky mimo meze účtenky (40000, „99999“, 1e20) | `invalid_line_source`, ne chyba databáze |
 * | celý náklad a zvlášť jeho položka v jedné faktuře (oběma pořadími) | `invalid_line_source`, nic se nezapíše |
 * | položka za 0 Kč a dobropis jiné položky | zůstane přeúčtovaná |
 * | odpojení fotky od nákladu s přeúčtovanou položkou | `cost_billed`; po odebrání z konceptu jde |
 * | nákupní ceny: součet položek sedí na částku s DPH / bez DPH / DPH neznámá | „včetně DPH“ / „bez DPH“ / nejde poznat; cizí měna v její měně |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    Queue::fake([ScanFileObject::class]);
    $this->company = Companies::create('Hájek podlahy');
    $user = Companies::user();
    Companies::addMember($this->company, $user);
    $this->owner = Actor::tradesman($this->company->id, $user->id);
    $this->job = DocumentDrafts::job($this->company);
    $this->first = DocumentDrafts::create($this->company, job: $this->job);
    $this->second = DocumentDrafts::create($this->company, job: $this->job);
    [$this->cost, $this->lines] = rebillReceipt($this->company, $this->owner, $this->job);
});

/**
 * Účtenka Hornbach Brno u zakázky `$job` s položkami Lepidlo (389,90) a Spárovačka (454,70), celkem 844,60 v měně
 * `$currency` s DPH `$vat`; vrátí `[cost_id, [line_id, line_id]]`.
 */
function rebillReceipt(Company $company, Actor $owner, string $job, string $currency = 'CZK', ?int $vat = null, int $total = 84460): array
{
    $photo = app(Files::class)->storeTrusted(Actor::system($company->id), FileFixtures::stream(FileFixtures::png('rebill'.$currency.$vat.$total)), 'company', $company->id, 'communication');
    $cost = CompanyActions::string(CompanyActions::run($company, new RecordCost(CostOrigin::ReceiptPhoto, $photo, $job, 'Hornbach Brno', '2026-11-20', $total, $currency, $vat, []), actor: $owner)->data['cost_id'] ?? null, 'Účtenka se nezapsala.');
    $line = fn (int $position, string $name, int $price) => ['position' => $position, 'name' => $name, 'quantity' => '1', 'unit' => 'piece', 'unit_price' => $price, 'total' => $price, 'unclear' => []];

    return [$cost, CompanyActions::run($company, new RecordReceiptLines($cost, $photo, [$line(1, 'Lepidlo', 38990), $line(2, 'Spárovačka', 45470)]), actor: $owner)->data['line_ids'] ?? []];
}

/** Položka faktury z účtenky za řečenou prodejní cenu. */
function rebillLine(?string $cost, ?string $receiptLine, string $name = 'Lepidlo', int $price = 45000): DraftLine
{
    return new DraftLine($name, '1', Unit::Piece, $price, null, 'said', null, false, $cost, $receiptLine);
}

/** Dobropis k vystavené faktuře `$invoice` s opravami `$corrections` za částku, kterou spočítá obsah dobropisu. */
function rebillCredit(Company $company, string $invoice, array $corrections): void
{
    $payable = CompanyContext::run($company->id, fn () => CreditNoteContent::of(Document::query()->findOrFail($invoice), $corrections, CreditNotes::REASON, 14, LocalDate::fromString('2026-12-01'))->totals->payable);
    $result = CreditNotes::issue($company, $invoice, $corrections, $payable);
    expect($result->ok())->toBeTrue($result->reason ?? '');
}

it('po položkách: různé položky téže účtenky jdou na dvě faktury téže zakázky, táž položka podruhé ne a výsledek řekne kde', function () {
    $first = DraftRevisions::revise($this->company, $this->first, 1, [rebillLine($this->cost, $this->lines[0])]);
    $other = DraftRevisions::revise($this->company, $this->second, 1, [rebillLine($this->cost, $this->lines[1], 'Spárovačka', 52000)]);
    $again = DraftRevisions::revise($this->company, $this->second, 2, [rebillLine($this->cost, $this->lines[1], 'Spárovačka', 52000), rebillLine($this->cost, $this->lines[0])]);

    expect($first->ok())->toBeTrue($first->reason ?? '')
        ->and($other->ok())->toBeTrue($other->reason ?? '')
        ->and($again->rejectionCode(''))->toBe('cost_already_billed')
        ->and($again->reason)->toBe('Tahle položka účtenky už je přeúčtovaná v konceptu faktury; podruhé ji fakturovat nejde.')
        ->and($again->data)->toMatchArray(['document_id' => $this->first, 'issued' => false, 'line' => 2]);
});

it('celý náklad na jedné faktuře a jeho položka na druhé se srazí oběma směry; na vystavené řekne číslo faktury', function () {
    DraftRevisions::revise($this->company, $this->first, 1, [rebillLine($this->cost, null, 'Materiál z Hornbachu', 90000)]);
    $item = DraftRevisions::revise($this->company, $this->second, 1, [rebillLine($this->cost, $this->lines[0])]);
    DraftRevisions::revise($this->company, $this->first, 2, [rebillLine($this->cost, $this->lines[1], 'Spárovačka', 52000)]);
    expect(Issuing::run($this->company, Issuing::action($this->company, $this->first))->ok())->toBeTrue();
    $whole = DraftRevisions::revise($this->company, $this->second, 1, [rebillLine($this->cost, null, 'Materiál z Hornbachu', 90000)]);
    $number = CompanyContext::run($this->company->id, fn () => IssuedPayment::numberOf(Document::query()->findOrFail($this->first)));

    expect($item->rejectionCode(''))->toBe('cost_already_billed')
        ->and($item->reason)->toBe(sprintf(DraftLineSources::RECEIPT_LINE_BILLED, BilledCosts::IN_DRAFT))
        ->and($whole->rejectionCode(''))->toBe('cost_already_billed')
        ->and($whole->reason)->toBe("Z nákladu, ze kterého položka je, už je něco přeúčtované na faktuře {$number}; celý náklad podruhé fakturovat nejde.")
        ->and($whole->data)->toMatchArray(['document_id' => $this->first, 'issued' => true]);
});

it('dobropis, který přeúčtovanou položku odečte celou, ji uvolní: jde přeúčtovat znovu a náklad zrušit', function () {
    expect(Issuing::issue($this->company, [rebillLine($this->cost, $this->lines[0]), DraftRevisions::line()], $this->first)->ok())->toBeTrue();
    $before = DraftRevisions::revise($this->company, $this->second, 1, [rebillLine($this->cost, $this->lines[0])]);

    rebillCredit($this->company, $this->first, [CreditNotes::quantity(1, '1')]);
    $after = DraftRevisions::revise($this->company, $this->second, 1, [rebillLine($this->cost, $this->lines[0], price: 47000)]);
    DraftRevisions::revise($this->company, $this->second, 2, [DraftRevisions::line()]);
    $cancelled = CompanyActions::run($this->company, new CancelCost($this->cost), actor: $this->owner);

    expect($before->rejectionCode(''))->toBe('cost_already_billed')
        ->and($after->ok())->toBeTrue($after->reason ?? '')
        ->and($cancelled->data['outcome'] ?? null)->toBe(CancelCost::CANCELLED);
});

it('částečný dobropis (sleva z položky) ani dobropis jiné položky přeúčtovanou položku neuvolní', function (Closure $corrections) {
    expect(Issuing::issue($this->company, [rebillLine($this->cost, $this->lines[0]), DraftRevisions::line()], $this->first)->ok())->toBeTrue();

    rebillCredit($this->company, $this->first, $corrections());
    $again = DraftRevisions::revise($this->company, $this->second, 1, [rebillLine($this->cost, $this->lines[0])]);
    $cancel = CompanyActions::run($this->company, new CancelCost($this->cost), actor: $this->owner);

    expect($again->rejectionCode(''))->toBe('cost_already_billed')
        ->and($again->data)->toMatchArray(['document_id' => $this->first, 'issued' => true])
        ->and($cancel->rejectionCode(''))->toBe(CancelCost::BILLED);
})->with([
    'sleva 100 Kč z přeúčtované položky' => [fn () => [CreditNotes::amount(1, 10000)]],
    'storno jiné položky' => [fn () => [CreditNotes::quantity(2, '20')]],
]);

it('čtení nákladu: položky účtenky s číslem a nákupní cenou a kde jsou přeúčtované', function () {
    DraftRevisions::revise($this->company, $this->first, 1, [rebillLine($this->cost, $this->lines[0])]);
    $read = fn () => CompanyContext::run($this->company->id, fn () => app(RecordKinds::class)->readForModel("costs/{$this->cost}", $this->owner));

    expect($read()['receipt_items'])->toBe([
        ['item' => 1, 'name' => 'Lepidlo', 'quantity' => '1', 'unit' => 'ks', 'purchase_unit_price' => '389,90 Kč', 'purchase_total' => '389,90 Kč', 'purchase_vat' => ReceiptLinesVat::UNKNOWN, 'rebilled' => 'v konceptu faktury'],
        ['item' => 2, 'name' => 'Spárovačka', 'quantity' => '1', 'unit' => 'ks', 'purchase_unit_price' => '454,70 Kč', 'purchase_total' => '454,70 Kč', 'purchase_vat' => ReceiptLinesVat::UNKNOWN],
    ])->and($read()['rebilled'])->toBeNull();

    DraftRevisions::revise($this->company, $this->first, 2, [rebillLine($this->cost, null, 'Materiál', 90000)]);

    expect($read()['rebilled'])->toBe('v konceptu faktury')
        ->and(array_column($read()['receipt_items'], 'rebilled'))->toBe(['v konceptu faktury', 'v konceptu faktury']);
});

it('položku účtenky model vybírá číslem: bez nákladu, neexistující číslo i položka odpojené fotky se odmítnou s pořadím', function (Closure $line, string $reason) {
    $rejected = null;
    try {
        CompanyContext::run($this->company->id, fn () => SaidInvoiceLines::from([
            ['name' => 'Pokládka', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 5000, 'price_list_item_id' => null, 'vat_code' => null],
            ['name' => 'Lepidlo', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => 450, 'price_list_item_id' => null, 'vat_code' => null, ...$line($this)],
        ]));
    } catch (Rejection $rejection) {
        $rejected = $rejection;
    }

    expect($rejected?->reasonCode)->toBe('invalid_line_source')
        ->and($rejected?->getMessage())->toBe($reason);
})->with([
    'číslo bez nákladu' => [fn ($t) => ['cost_id' => null, 'receipt_item' => 1], 'Položka 2: číslo položky účtenky patří jen k položce s cost_id nákladu, ke kterému účtenka patří.'],
    'účtenka takovou položku nemá' => [fn ($t) => ['cost_id' => $t->cost, 'receipt_item' => 3], 'Položka 2: účtenka toho nákladu položku číslo 3 nemá. Vezmi číslo položky z get_record nákladu.'],
    'položka fotky, která už k nákladu nepatří' => [function ($t) {
        CompanyActions::run($t->company, new RunStatement('update costs set file_id = null, origin = ? where id = ?', ['spoken', $t->cost]));

        return ['cost_id' => $t->cost, 'receipt_item' => 1];
    }, 'Položka 2: účtenka toho nákladu položku číslo 1 nemá. Vezmi číslo položky z get_record nákladu.'],
    // Mimo meze účtenky (review #2162 L4): dřív chyba databáze (`smallint`) nebo převodu, ne odmítnutí.
    'číslo mimo meze' => [fn ($t) => ['cost_id' => $t->cost, 'receipt_item' => 40000], 'Položka 2: účtenka toho nákladu položku číslo 40000 nemá. Vezmi číslo položky z get_record nákladu.'],
    'číslo mimo meze jako text' => [fn ($t) => ['cost_id' => $t->cost, 'receipt_item' => '99999'], 'Položka 2: účtenka toho nákladu položku číslo 99999 nemá. Vezmi číslo položky z get_record nákladu.'],
    'obří desetinné číslo' => [fn ($t) => ['cost_id' => $t->cost, 'receipt_item' => 1e20], sprintf('Položka 2: účtenka toho nákladu položku číslo %d nemá. Vezmi číslo položky z get_record nákladu.', PHP_INT_MAX)],
    'první položka za mezí' => [fn ($t) => ['cost_id' => $t->cost, 'receipt_item' => 101], 'Položka 2: účtenka toho nákladu položku číslo 101 nemá. Vezmi číslo položky z get_record nákladu.'],
]);

it('číslo položky, které číslem není, celý náklad tiše nepřeúčtuje', function (mixed $item, ?int $position) {
    $from = fn () => CompanyContext::run($this->company->id, fn () => SaidInvoiceLines::from([
        ['name' => 'Spárovačka', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => 520, 'price_list_item_id' => null, 'vat_code' => null, 'cost_id' => $this->cost, 'receipt_item' => $item],
    ]));
    $rejected = null;
    try {
        $line = $from()[0];
    } catch (Rejection $rejection) {
        $rejected = $rejection;
    }

    expect($position === null ? $rejected?->reasonCode : $line->sourceReceiptLineId)->toBe($position === null ? 'invalid_line_source' : $this->lines[$position - 1])
        ->and($rejected?->getMessage())->toBe($position === null ? 'Položka 1: číslo položky účtenky musí být celé číslo (item) z get_record nákladu.' : null);
})->with([
    'text' => ['x', null],
    'pravda' => [true, null],
    'desetinné' => [2.5, null],
    'prázdný text' => ['', null],
    'celé desetinné 2.0' => [2.0, 2],
    'číslo jako text' => ['2', 2],
]);

it('celý náklad a zvlášť jeho položka v téže faktuře se srazí oběma pořadími; rozepsání celého nákladu projde', function () {
    $whole = rebillLine($this->cost, null, 'Materiál z Hornbachu', 90000);
    $wholeFirst = DraftRevisions::revise($this->company, $this->first, 1, [$whole, rebillLine($this->cost, $this->lines[0])]);
    $itemFirst = DraftRevisions::revise($this->company, $this->first, 1, [rebillLine($this->cost, $this->lines[1], 'Spárovačka', 52000), $whole]);
    $split = DraftRevisions::revise($this->company, $this->first, 1, [$whole, rebillLine($this->cost, null, 'Doprava', 20000)]);

    expect([$wholeFirst->rejectionCode(''), $wholeFirst->reason, $wholeFirst->data['line'] ?? null])->toBe(['invalid_line_source', DraftLineSources::WHOLE_AND_ITEM, 2])
        ->and([$itemFirst->rejectionCode(''), $itemFirst->reason, $itemFirst->data['line'] ?? null])->toBe(['invalid_line_source', DraftLineSources::WHOLE_AND_ITEM, 2])
        ->and($split->ok())->toBeTrue($split->reason ?? '');
});

it('položku za 0 Kč dobropis jiné položky neuvolní', function () {
    expect(Issuing::issue($this->company, [rebillLine($this->cost, $this->lines[0], price: 0), DraftRevisions::line()], $this->first)->ok())->toBeTrue();

    rebillCredit($this->company, $this->first, [CreditNotes::quantity(2, '20')]);
    $again = DraftRevisions::revise($this->company, $this->second, 1, [rebillLine($this->cost, $this->lines[0])]);

    expect($again->rejectionCode(''))->toBe('cost_already_billed');
});

it('fotku s přeúčtovanou položkou od nákladu odpojit nejde; po odebrání z konceptu jde', function () {
    $spoken = CompanyActions::string(CompanyActions::run($this->company, new RecordCost(CostOrigin::Spoken, null, $this->job, null, '2026-11-20', 84460, 'CZK', null, [], 'Materiál na dlažbu'), actor: $this->owner)->data['cost_id'] ?? null, 'Náklad se nezapsal.');
    $photo = app(Files::class)->storeTrusted(Actor::system($this->company->id), FileFixtures::stream(FileFixtures::png('detach')), 'company', $this->company->id, 'communication');
    expect(CompanyActions::run($this->company, new AttachCostReceipt($spoken, $photo, 84460, 'CZK', 84460, 'CZK'), actor: $this->owner)->ok())->toBeTrue();
    $line = fn (int $position, string $name, int $price) => ['position' => $position, 'name' => $name, 'quantity' => '1', 'unit' => 'piece', 'unit_price' => $price, 'total' => $price, 'unclear' => []];
    $lines = CompanyActions::run($this->company, new RecordReceiptLines($spoken, $photo, [$line(1, 'Lepidlo', 38990), $line(2, 'Spárovačka', 45470)]), actor: $this->owner)->data['line_ids'] ?? [];
    DraftRevisions::revise($this->company, $this->first, 1, [rebillLine($spoken, $lines[1], 'Spárovačka', 52000)]);

    $refused = CompanyActions::run($this->company, new DetachCostReceipt($photo), actor: $this->owner);
    DraftRevisions::revise($this->company, $this->first, 2, [DraftRevisions::line()]);
    $detached = CompanyActions::run($this->company, new DetachCostReceipt($photo), actor: $this->owner);

    expect([$refused->rejectionCode(''), $refused->reason])->toBe([BilledCosts::REJECTION, DetachCostReceipt::IN_DRAFT])
        ->and($detached->ok())->toBeTrue($detached->reason ?? '');
});

it('nákupní ceny řeknou, jestli jsou s DPH, podle toho, na co sedí součet položek; cizí měna zůstane v ní', function (string $currency, ?int $vat, int $total, string $expected, string $price) {
    [$cost] = rebillReceipt($this->company, $this->owner, $this->job, $currency, $vat, $total);
    $items = CompanyContext::run($this->company->id, fn () => app(RecordKinds::class)->readForModel("costs/{$cost}", $this->owner))['receipt_items'];

    expect(array_column($items, 'purchase_vat'))->toBe([$expected, $expected])
        ->and($items[0]['purchase_unit_price'])->toBe($price);
})->with([
    'součet = zaplaceno s DPH' => ['CZK', 14658, 84460, ReceiptLinesVat::WITH_VAT, '389,90 Kč'],
    'součet = bez DPH' => ['CZK', 17737, 102197, ReceiptLinesVat::WITHOUT_VAT, '389,90 Kč'],
    'DPH na účtence nečitelná' => ['CZK', null, 84460, ReceiptLinesVat::UNKNOWN, '389,90 Kč'],
    'součet nesedí na nic' => ['CZK', 14658, 99900, ReceiptLinesVat::UNKNOWN, '389,90 Kč'],
    'cizí měna' => ['EUR', 14658, 84460, ReceiptLinesVat::WITH_VAT, '389,90 EUR'],
    // Review #2162 L5: obojí sedí v toleranci, a zaokrouhlení hotovosti v toleranci.
    'malá DPH, sedí obojí' => ['CZK', 100, 84460, ReceiptLinesVat::UNKNOWN, '389,90 Kč'],
    'zaokrouhlení hotovosti' => ['CZK', 14658, 84500, ReceiptLinesVat::WITH_VAT, '389,90 Kč'],
]);
