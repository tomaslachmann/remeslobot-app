<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\ProposeInvoice\SaidInvoiceLines;
use App\Domain\Company\Company;
use App\Domain\Costs\Actions\CancelCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\Actions\RecordReceiptLines;
use App\Domain\Costs\CostOrigin;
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

/** Účtenka Hornbach Brno u zakázky `$job` s položkami Lepidlo (389,90 Kč) a Spárovačka (454,70 Kč); vrátí `[cost_id, [line_id, line_id]]`. */
function rebillReceipt(Company $company, Actor $owner, string $job): array
{
    $photo = app(Files::class)->storeTrusted(Actor::system($company->id), FileFixtures::stream(FileFixtures::png('rebill')), 'company', $company->id, 'communication');
    $cost = CompanyActions::string(CompanyActions::run($company, new RecordCost(CostOrigin::ReceiptPhoto, $photo, $job, 'Hornbach Brno', '2026-11-20', 84460, 'CZK', null, []), actor: $owner)->data['cost_id'] ?? null, 'Účtenka se nezapsala.');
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
        ['item' => 1, 'name' => 'Lepidlo', 'quantity' => '1', 'unit' => 'ks', 'purchase_unit_price' => '389,90 Kč', 'purchase_total' => '389,90 Kč', 'rebilled' => 'v konceptu faktury'],
        ['item' => 2, 'name' => 'Spárovačka', 'quantity' => '1', 'unit' => 'ks', 'purchase_unit_price' => '454,70 Kč', 'purchase_total' => '454,70 Kč'],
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
]);
