<?php

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Seal\Seal;
use App\Domain\Documents\Seal\SealChain;
use App\Domain\Documents\Totals\ComputedTotals;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\PriceList\Check\PriceListCheck;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Actions\SetRawTimezone;
use Tests\Support\CheckConstraints;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Dictation\PreviewBlocks;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;
use Tests\Support\Jobs;
use Tests\Support\PriceList;

beforeEach(fn () => PriceList::acceptSignatures());

/** @return list<array<string, mixed>> */
function documentLines(Company $company, string $documentId): array
{
    return CompanyContext::run($company->id, fn () => DB::table('document_lines')->where('document_id', $documentId)->orderBy('position')
        ->get(['position', 'name', 'quantity', 'unit', 'unit_price', 'vat_code', 'vat_mode', 'vat_rate_bp', 'origin', 'price_list_item_id'])
        ->map(fn (object $line) => (array) $line)->all());
}

it('vystavení dá konceptu číslo, položky a součty z položek konceptu, snapshot stran a pečeť', function () {
    $company = Companies::create('Hájek');
    $vinyl = PriceList::confirmedItem($company);
    $id = Issuing::draft($company, [Issuing::listedRow($vinyl), Issuing::freeRow()]);
    $preview = Issuing::preview($company, $id);

    $result = Issuing::run($company, Issuing::action($company, $id, $preview));
    $document = DocumentDrafts::load($company, $id);

    // Verze 2 je po úpravě konceptu, vystavení ji posune na 3.
    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and($preview->totals->payable)->toBe(980000)
        ->and($result->data)->toMatchArray(['document_id' => $id, 'version' => 3, 'number' => 1, 'year' => $company->today()->year, 'seal_hash' => $document->seal_hash])
        ->and([$document->state, $document->number, $document->version, $document->seal_no, $document->prev_seal_hash])->toBe([Document::ISSUED, 1, 3, 1, null])
        ->and($document->seal_hash)->toMatch('/^[0-9a-f]{64}$/')
        ->and([$document->taxable_date, $document->price_basis])->toBe([(string) $company->today(), 'net'])
        // Součty jsou přesně ty z náhledu, nic se nepočítá znovu jinak.
        ->and($document->totals)->toEqual($preview->totals->toArray())
        ->and($document->supplier_snapshot)->toMatchArray(['name' => 'Hájek', 'vat_payer' => false])
        ->and($document->buyer_snapshot)->toEqual([
            'person_id' => Jobs::load($company, $document->job_id)->customer_person_id, 'name' => 'Jan Novák', 'ico' => null, 'dic' => null,
            'address' => ['street' => null, 'building_number' => null, 'city' => null, 'postal_code' => null, 'country' => null],
        ])
        ->and(documentLines($company, $id))->toEqual([
            ['position' => 1, 'name' => 'Pokládka vinylu', 'quantity' => '20.000', 'unit' => 'square_metre', 'unit_price' => 35000, 'vat_code' => null, 'vat_mode' => 'non_payer', 'vat_rate_bp' => 0, 'origin' => 'price_list', 'price_list_item_id' => $vinyl],
            ['position' => 2, 'name' => 'baterie', 'quantity' => '2.000', 'unit' => 'piece', 'unit_price' => 140000, 'vat_code' => null, 'vat_mode' => 'non_payer', 'vat_rate_bp' => 0, 'origin' => 'said', 'price_list_item_id' => null],
        ])
        ->and(CompanyActions::events($company, 'document.issued'))->toEqual([
            ['type' => 'document.issued', 'aggregate_id' => $id, 'payload' => ['job_id' => $document->job_id, 'doc_type' => 'invoice', 'year' => $company->today()->year, 'number' => 1]],
        ]);
});

it('řečená cena položky z ceníku platí pro doklad, nese položku ceníku a ceník nemění', function () {
    $company = Companies::create('Hájek');
    $vinyl = PriceList::confirmedItem($company);
    $id = DocumentDrafts::create($company);

    $result = Issuing::issue($company, [Issuing::listedRow($vinyl, said: 38000)], $id);

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and(documentLines($company, $id)[0])->toMatchArray(['unit_price' => 38000, 'origin' => 'said', 'price_list_item_id' => $vinyl])
        ->and(DocumentDrafts::load($company, $id)->totals['payable'])->toBe(760000)
        ->and(PriceList::load($company, $vinyl)->unit_price)->toBe(35000);
});

it('změna ceníku před vystavením skončí otázkou a doklad nevznikne; po úpravě konceptu novou cenou projde', function () {
    $company = Companies::create('Hájek');
    $vinyl = PriceList::confirmedItem($company);
    $id = Issuing::draft($company, [Issuing::listedRow($vinyl)]);
    $seen = Issuing::action($company, $id);
    PriceList::changePrice($company, $vinyl, 38000);

    $asked = Issuing::run($company, $seen);

    expect($asked->outcome)->toBe(Outcome::Rejected)
        ->and($asked->rejectionCode('none'))->toBe(PriceListCheck::CHANGED)
        ->and($asked->reason)->toContain('Počítat novou cenou?')
        ->and(DocumentDrafts::load($company, $id)->state)->toBe(Document::DRAFT)
        ->and(DocumentDrafts::count($company, 'number_series'))->toBe(0);

    // „Ano, počítat novou cenou“: úprava konceptu novou cenou a vystavení z nového náhledu.
    Issuing::draft($company, [Issuing::listedRow($vinyl, listPrice: 38000)], $id);
    $again = Issuing::run($company, Issuing::action($company, $id));

    expect($again->ok())->toBeTrue($again->reason ?? '')
        ->and($again->data['number'])->toBe(1)
        ->and(DocumentDrafts::load($company, $id)->totals['payable'])->toBe(760000);
});

it('řádek s řečenou cenou se při změně ceníku neptá', function () {
    $company = Companies::create('Hájek');
    $vinyl = PriceList::confirmedItem($company);
    $id = Issuing::draft($company, [Issuing::listedRow($vinyl, said: 38000)]);
    $seen = Issuing::action($company, $id);
    PriceList::changePrice($company, $vinyl, 40000);

    $result = Issuing::run($company, $seen);

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and(documentLines($company, $id)[0])->toMatchArray(['unit_price' => 38000, 'origin' => 'said', 'price_list_item_id' => $vinyl]);
});

it('stará částka s jiným obsahem konceptu neprojde: řemeslník schvaluje částku, kterou viděl', function () {
    $company = Companies::create('Hájek');
    $id = Issuing::draft($company, [Issuing::freeRow()]);
    $seen = Issuing::preview($company, $id);
    Issuing::draft($company, [Issuing::freeRow(150000)], $id);

    $result = Issuing::run($company, Issuing::input($company, $id, $seen->totals->payable, $seen->digest()));

    expect($result->rejectionCode('none'))->toBe('total_changed')
        ->and($result->data['payable'] ?? null)->toBe(300000)
        ->and(DocumentDrafts::load($company, $id)->state)->toBe(Document::DRAFT);
});

/** Firma plátce s cenami s DPH a potvrzenou položkou ceníku v základní sazbě. */
function grossPayerWithItem(Company $company): string
{
    CompanyActions::run($company, new RunStatement("update companies set vat_payer = true, price_basis = 'gross' where id = ?", [$company->id]));
    $item = CompanyActions::string(PriceList::add($company, vatCode: 'standard')->data['item_id'] ?? null, 'Položka nevznikla.');
    PriceList::confirm($company, $item);

    return $item;
}

it('jiný rozpis při stejné částce k úhradě neprojde: řemeslník schvaluje i základ a DPH, které viděl', function (Closure $change, string $code) {
    $company = Companies::create('Hájek');
    $vinyl = grossPayerWithItem($company);
    $id = Issuing::draft($company, [Issuing::listedRow($vinyl, vatCode: 'standard')]);
    $seen = Issuing::preview($company, $id);
    // Mezi náhledem a schválením se v konceptu změní sazba nebo název položky, nebo firma přestane být plátce; vstup nese
    // aktuální verzi, ať rozhoduje otisk.
    $change($company, $id, $vinyl);

    $result = Issuing::run($company, Issuing::input($company, $id, $seen->totals->payable, $seen->digest()));

    expect($seen->totals->payable)->toBe(700000)
        ->and($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->rejectionCode('none'))->toBe($code)
        ->and(DocumentDrafts::load($company, $id)->state)->toBe(Document::DRAFT)
        ->and(DocumentDrafts::count($company, 'number_series'))->toBe(0);
})->with([
    // U cen s DPH je částka k úhradě na sazbě nezávislá: 7 000 Kč zůstává, mění se základ a DPH.
    'jiná sazba položky' => [fn ($company, $id, $vinyl) => Issuing::draft($company, [Issuing::listedRow($vinyl, vatCode: 'reduced')], $id), 'preview_changed'],
    'jiný název položky' => [fn ($company, $id) => CompanyActions::run($company, new RunStatement("update document_lines set name = 'Pokládka koberce'")), 'preview_changed'],
    // Sazba položky k plátcovství nesedí.
    'firma přestala být plátce' => [fn ($company) => CompanyActions::run($company, new RunStatement('update companies set vat_payer = false')), 'vat_code_not_applicable'],
]);

it('rozpis, který se nezměnil, plátci s cenami s DPH projde a doklad nese základ a DPH z náhledu', function () {
    $company = Companies::create('Hájek');
    $vinyl = grossPayerWithItem($company);
    $id = DocumentDrafts::create($company);

    $result = Issuing::issue($company, [Issuing::listedRow($vinyl, vatCode: 'standard')], $id);
    $document = DocumentDrafts::load($company, $id);

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and([$document->price_basis, $document->totals['payable'], $document->totals['vat'], $document->supplier_snapshot['vat_payer']])->toBe(['gross', 700000, 121488, true])
        ->and(documentLines($company, $id)[0])->toMatchArray(['vat_code' => 'standard', 'vat_mode' => 'standard', 'vat_rate_bp' => 2100]);
});

it('položka s odhadnutou sazbou se nevystaví a vystavení označí jen ji (zakladatel 25. 11. 2026)', function () {
    $company = Companies::create('Hájek');
    $vinyl = grossPayerWithItem($company);
    $id = Issuing::draft($company, [Issuing::freeRow(vatCode: 'standard', estimated: true), Issuing::listedRow($vinyl, vatCode: 'standard')]);

    $result = Issuing::run($company, Issuing::input($company, $id, 980000));

    expect($result->rejectionCode('none'))->toBe('document_incomplete')
        ->and($result->data['unknown_lines'] ?? null)->toBe([1])
        ->and(DocumentDrafts::load($company, $id)->state)->toBe(Document::DRAFT)
        ->and(DocumentDrafts::count($company, 'number_series'))->toBe(0);
});

it('vystavení odmítne vstup, který nesedí s náhledem, a číslo nespotřebuje', function (Closure $arrange, string $code) {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::create($company);

    $result = Issuing::run($company, $arrange($company, $id));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->rejectionCode('none'))->toBe($code)
        ->and(DocumentDrafts::load($company, $id)->state)->toBe(Document::DRAFT)
        ->and(DocumentDrafts::take($company))->toBe(1);
})->with([
    'jiná částka k úhradě' => [fn ($company, $id) => Issuing::input($company, Issuing::draft($company, [Issuing::freeRow()], $id), 280001), 'total_changed'],
    'jiný otisk rozpisu' => [fn ($company, $id) => Issuing::input($company, Issuing::draft($company, [Issuing::freeRow()], $id), 280000, str_repeat('0', 64)), 'preview_changed'],
    'koncept bez položek' => [fn ($company, $id) => Issuing::input($company, $id, 0), 'document_incomplete'],
]);

it('náhled diktátu převede řádky na položky dokladu (převzetí do konceptu #1160)', function (array $row, ?string $code) {
    $company = Companies::create('Hájek');
    $preview = Issuing::dictationPreview($company, Issuing::dictation($company, ['r1' => $row]));
    $content = fn () => DocumentContent::fromPreview($preview, $company->today(), new PaymentTerms(PaymentMethod::Cash));

    if ($code === null) {
        expect($content()->lines[0])->toMatchArray(['quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 500000])
            ->and($content()->totals->payable)->toBe(500000);
    } else {
        expect($content)->toThrow(fn (Rejection $rejection) => expect($rejection->reasonCode)->toBe($code));
    }
})->with([
    'cena za celý řádek je jedna položka paušálem' => [['item' => PreviewBlocks::free(), 'quantity' => PreviewBlocks::quantity(2), 'unit' => PreviewBlocks::unit('piece'), 'price' => PreviewBlocks::price(500000, 'per_line')], null],
    'volná položka bez jednotky' => [['item' => PreviewBlocks::free(), 'quantity' => PreviewBlocks::quantity(2), 'price' => PreviewBlocks::price(140000)], 'invalid_document_line'],
    'řádek, který nejde spočítat' => [['item' => PreviewBlocks::free('lišta')], 'document_incomplete'],
]);

it('vystavení chce podpis zařízení, platnou verzi a koncept', function () {
    $company = Companies::create('Hájek');
    $id = Issuing::draft($company, [Issuing::freeRow()]);

    expect(Issuing::run($company, Issuing::action($company, $id), signature: null)->outcome)->toBe(Outcome::RejectedSignature)
        ->and(Issuing::run($company, Issuing::action($company, $id, version: 1))->outcome)->toBe(Outcome::Conflict)
        ->and(DocumentDrafts::load($company, $id)->state)->toBe(Document::DRAFT)
        ->and(Issuing::run($company, Issuing::action($company, $id, version: 2))->ok())->toBeTrue()
        // Podruhé už ne: verze se vystavením posunula a vystavený doklad se nevystavuje.
        ->and(Issuing::run($company, new IssueDocument($id, 2, 280000, str_repeat('0', 64), PaymentMethod::Cash))->outcome)->toBe(Outcome::Conflict)
        ->and(Issuing::run($company, Issuing::input($company, $id, 280000, str_repeat('0', 64)))->rejectionCode('none'))->toBe('document_already_issued')
        ->and(DocumentDrafts::count($company, 'number_series'))->toBe(1)
        ->and(DocumentDrafts::take($company))->toBe(2);
});

it('úprava konceptu po náhledu posune verzi, takže starý souhlas nic nevystaví', function () {
    $company = Companies::create('Hájek');
    $id = Issuing::draft($company, [Issuing::freeRow()]);
    $seen = Issuing::action($company, $id);
    Issuing::draft($company, [Issuing::freeRow()], $id);

    expect(Issuing::run($company, $seen)->outcome)->toBe(Outcome::Conflict)
        ->and(DocumentDrafts::load($company, $id)->state)->toBe(Document::DRAFT)
        ->and(Issuing::run($company, Issuing::action($company, $id))->ok())->toBeTrue();
});

it('dobropis akce vystavení faktury nevystaví', function () {
    $company = Companies::create('Hájek');
    $job = DocumentDrafts::job($company);
    $invoice = DocumentDrafts::create($company, job: $job);
    DocumentDrafts::issue($company, $invoice);
    $creditNote = DocumentDrafts::create($company, CreditNoteType::NAME, $job, $invoice);

    $result = Issuing::run($company, new IssueDocument($creditNote, 1, 280000, str_repeat('0', 64), PaymentMethod::Cash));

    expect($result->rejectionCode('none'))->toBe('corrective_document_not_supported')
        ->and(DocumentDrafts::load($company, $creditNote)->state)->toBe(Document::DRAFT);
});

it('otisk náhledu váže i součty, rozpis, způsob platby a lhůtu splatnosti, ne jen položky', function () {
    $content = DocumentDrafts::content();
    $other = DocumentTotals::compute([new LineItem('20.000', 35001, 'non_payer')], 'net', $content->taxableDate, PaymentMethod::Cash, new VatRateSchedule([]));
    $with = fn (PaymentTerms $payment) => (new DocumentContent($content->lines, $content->totals, $content->priceBasis, $content->taxableDate, $payment))->digest();
    $account = ['number' => '123/0600', 'iban' => Issuing::OTHER_IBAN];

    expect((new DocumentContent($content->lines, $other, $content->priceBasis, $content->taxableDate, $content->payment))->digest())->not->toBe($content->digest())
        ->and((new DocumentContent($content->lines, $content->totals, 'gross', $content->taxableDate, $content->payment))->digest())->not->toBe($content->digest())
        // Částka na celé koruny je v hotovosti i bezhotovostně stejná, otisk ne.
        ->and($with(new PaymentTerms(PaymentMethod::Cashless, bankAccount: $account)))->not->toBe($content->digest())
        ->and($with(new PaymentTerms(PaymentMethod::Cash, bankAccount: $account)))->not->toBe($content->digest())
        ->and($with(new PaymentTerms(PaymentMethod::Cash, bankAccount: ['number' => '19-2000145399/0800', 'iban' => Issuing::ACCOUNT_IBAN])))->not->toBe($with(new PaymentTerms(PaymentMethod::Cash, bankAccount: $account)))
        ->and($with(new PaymentTerms(PaymentMethod::Cash, 15)))->not->toBe($content->digest())
        ->and($with(new PaymentTerms(PaymentMethod::Cash, 14)))->toBe($content->digest())
        ->and(DocumentDrafts::content()->digest())->toBe($content->digest());
});

it('obsah odmítne součty spočítané s jiným způsobem platby, než jaký se zapečetí', function (PaymentMethod $computed, PaymentMethod $sealed) {
    $content = DocumentDrafts::content();
    // 1 ks za 1 400,49 Kč: v hotovosti zaokrouhlení +0,51 Kč.
    $totals = DocumentTotals::compute([new LineItem('1.000', 140049, 'non_payer')], 'net', $content->taxableDate, $computed, new VatRateSchedule([]));
    $account = ['number' => '123/0600', 'iban' => Issuing::OTHER_IBAN];

    expect(fn () => new DocumentContent($content->lines, $totals, $content->priceBasis, $content->taxableDate, new PaymentTerms($sealed, bankAccount: $account)))
        ->toThrow(LogicException::class, 'Součty dokladu nejsou spočítané se způsobem platby dokladu.')
        ->and((new DocumentContent($content->lines, $totals, $content->priceBasis, $content->taxableDate, new PaymentTerms($computed, bankAccount: $account)))->totals)->toBe($totals);
})->with([
    'bezhotovostní doklad se zaokrouhlením hotovosti' => [PaymentMethod::Cash, PaymentMethod::Cashless],
    'hotovostní doklad s haléři k úhradě' => [PaymentMethod::Cashless, PaymentMethod::Cash],
]);

it('zaokrouhlení k úhradě hlídá typ dokladu: faktura přesně, dobropis jako rozdíl o méně než jednotku', function (int $price, int $wrong, int $right) {
    $company = Companies::create('Hájek');
    $content = DocumentDrafts::content();
    $exact = DocumentTotals::compute([new LineItem('1.000', $price, 'non_payer')], 'net', $content->taxableDate, PaymentMethod::Cash, new VatRateSchedule([]));
    $off = new ComputedTotals($exact->lines, $exact->recap, $exact->base, $exact->vat, $exact->total, $wrong - $price, $wrong, $exact->notices);
    $with = fn (ComputedTotals $totals) => new DocumentContent([[...$content->lines[0], 'quantity' => '1.000', 'unit_price' => $price]], $totals, 'net', $content->taxableDate, new PaymentTerms(PaymentMethod::Cash));
    $invoice = DocumentDrafts::create($company);
    $credit = fn () => DocumentDrafts::create($company, CreditNoteType::NAME, DocumentDrafts::load($company, $invoice)->job_id, $invoice);

    expect($exact->payable)->toBe($right)
        ->and(fn () => CompanyActions::run($company, new IssueDocumentContent($invoice, content: $with($off))))->toThrow(LogicException::class, 'Částka k úhradě neodpovídá zaokrouhlení typu dokladu.')
        ->and(DocumentDrafts::load($company, $invoice)->state)->toBe(Document::DRAFT)
        ->and(CompanyActions::run($company, new IssueDocumentContent($invoice, content: $with($exact)))->ok())->toBeTrue()
        ->and(CompanyActions::run($company, new IssueDocumentContent($credit(), content: $with($off)))->ok())->toBeTrue();
})->with([
    // Od součtu méně než korunu, ale ne přesné zaokrouhlení: faktura ho mít nesmí, dobropis jako rozdíl zaokrouhlení ano.
    'hotově 100,30 Kč s k úhradě 101 Kč (správně 100)' => [10030, 10100, 10000],
    'hotově 100,50 Kč s k úhradě 100 Kč (správně 101)' => [10050, 10000, 10100],
]);

it('obsah odmítne k úhradě o celou jednotku platby od součtu, i když je jejím násobkem', function () {
    $content = DocumentDrafts::content();
    // 100 Kč v hotovosti s k úhradě 101 Kč: násobek koruny, ale o celou korunu od součtu.
    $exact = DocumentTotals::compute([new LineItem('1.000', 10000, 'non_payer')], 'net', $content->taxableDate, PaymentMethod::Cash, new VatRateSchedule([]));
    $whole = new ComputedTotals($exact->lines, $exact->recap, $exact->base, $exact->vat, $exact->total, 100, 10100, $exact->notices);

    expect(fn () => new DocumentContent([[...$content->lines[0], 'quantity' => '1.000', 'unit_price' => 10000]], $whole, 'net', $content->taxableDate, new PaymentTerms(PaymentMethod::Cash)))
        ->toThrow(LogicException::class, 'Součty dokladu nejsou spočítané se způsobem platby dokladu.');
});

it('okamžik vystavení je na celé sekundy, takže pečeť sedí s tím, co drží databáze', function () {
    $company = Companies::create('Hájek');
    $this->travelTo('2026-11-05 12:00:00.700000 UTC');

    $result = Issuing::issue($company, [Issuing::freeRow()]);

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and(DocumentDrafts::load($company, $result->data['document_id'])->issued_at->format('Y-m-d H:i:s.u'))->toBe('2026-11-05 12:00:00.000000')
        ->and(CompanyContext::run($company->id, fn () => SealChain::firstBreak()))->toBeNull();
});

it('pečeť dokladu závisí na pečeti předchozího dokladu i na důvodu opravy', function () {
    $company = Companies::create('Hájek');
    $document = DocumentDrafts::load($company, DocumentDrafts::issuedWithLine($company));
    $hash = fn (?string $previous, ?string $reason = null) => CompanyContext::run($company->id, fn () => Seal::hash([
        'id' => $document->id, 'doc_type' => $document->doc_type, 'year' => $company->today()->year, 'number' => $document->number, 'issued_at' => $document->issued_at,
        'taxable_date' => $document->taxable_date, 'issue_date' => $document->issue_date, 'due_date' => $document->due_date, 'payment_method' => $document->payment_method, 'price_basis' => $document->price_basis, 'original_document_id' => null,
        'correction_reason' => $reason, 'supplier_snapshot' => $document->supplier_snapshot, 'buyer_snapshot' => $document->buyer_snapshot, 'totals' => $document->totals, 'seal_no' => $document->seal_no,
    ], $previous));

    expect($hash(null))->toBe($document->seal_hash)
        ->and($hash(str_repeat('a', 64)))->not->toBe($document->seal_hash)
        ->and($hash(null, 'Účtováno o hodinu víc.'))->not->toBe($document->seal_hash);
});

it('rok řady i den vystavení jsou z okamžiku vystavení v časovém pásmu firmy, ne v UTC', function () {
    $company = Companies::create('Hájek');

    // 31. 12. ve 23:30 pražského času: řada starého roku.
    $this->travelTo('2026-12-31 22:30:00 UTC');
    $old = Issuing::issue($company, [Issuing::freeRow()]);
    // 1. 1. v 00:30 pražského času je v UTC ještě 31. 12.: řada nového roku začíná jedničkou.
    $this->travelTo('2026-12-31 23:30:00 UTC');
    $new = Issuing::issue($company, [Issuing::freeRow()]);
    $again = Issuing::issue($company, [Issuing::freeRow()]);

    expect([$old->data['year'], $old->data['number']])->toBe([2026, 1])
        ->and([$new->data['year'], $new->data['number']])->toBe([2027, 1])
        ->and([$again->data['year'], $again->data['number']])->toBe([2027, 2])
        ->and(DocumentDrafts::load($company, $old->data['document_id'])->issue_date)->toBe('2026-12-31')
        ->and(DocumentDrafts::load($company, $new->data['document_id'])->issue_date)->toBe('2027-01-01')
        ->and(DocumentDrafts::load($company, $new->data['document_id'])->taxable_date)->toBe('2027-01-01')
        ->and(DocumentDrafts::count($company, 'number_series'))->toBe(2);
});

it('změna pásma firmy po vystavení den vystavení nezmění a řetěz pečetí dál sedí', function () {
    $company = Companies::create('Hájek');
    // 4. 11. ve 23:30 UTC je v Praze už 5. 11.
    $this->travelTo('2026-11-04 23:30:00 UTC');
    $id = Issuing::issue($company, [Issuing::freeRow()])->data['document_id'];

    CompanyActions::run($company, new SetRawTimezone('UTC'));

    expect(DocumentDrafts::load($company, $id)->issue_date)->toBe('2026-11-05')
        ->and(CompanyContext::run($company->id, fn () => SealChain::firstBreak()))->toBeNull();
});

it('splatnost je místní den vystavení plus lhůta, i přes konec měsíce, roku, únor a změnu času', function (string $now, int $days, string $issueDate, string $dueDate) {
    $company = Companies::create('Hájek');
    $this->travelTo($now);
    $id = Issuing::draft($company, [Issuing::freeRow()]);

    $result = Issuing::run($company, Issuing::action($company, $id, payment: new PaymentTerms(PaymentMethod::Cash, $days)));
    $document = DocumentDrafts::load($company, $id);

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and([$document->issue_date, $document->due_date, $document->payment_method])->toBe([$issueDate, $dueDate, 'cash'])
        ->and(CompanyContext::run($company->id, fn () => SealChain::firstBreak()))->toBeNull();
})->with([
    'přes konec měsíce' => ['2026-11-20 09:00:00 UTC', 14, '2026-11-20', '2026-12-04'],
    // 31. 12. ve 23:30 pražského času.
    'přes konec roku' => ['2026-12-31 22:30:00 UTC', 14, '2026-12-31', '2027-01-14'],
    // 1. 1. v 00:30 pražského času je v UTC ještě 31. 12.: lhůta běží od místního dne.
    'od místního dne, ne od UTC' => ['2026-12-31 23:30:00 UTC', 14, '2027-01-01', '2027-01-15'],
    'přes únor' => ['2027-02-20 09:00:00 UTC', 14, '2027-02-20', '2027-03-06'],
    'přes únor přestupného roku' => ['2028-02-20 09:00:00 UTC', 14, '2028-02-20', '2028-03-05'],
    // 27. 3. ve 23:30 pražského času, v noci na 28. 3. 2027 začíná letní čas: den má 23 hodin.
    'přes změnu času' => ['2027-03-27 22:30:00 UTC', 1, '2027-03-27', '2027-03-28'],
    'v den vystavení' => ['2026-11-20 09:00:00 UTC', 0, '2026-11-20', '2026-11-20'],
    'nejdelší lhůta' => ['2026-11-20 09:00:00 UTC', PaymentTerms::MAX_DUE_DAYS, '2026-11-20', '2027-11-20'],
]);

it('bez zadaných podmínek se vystaví bezhotovostně se splatností za 14 dní', function () {
    $company = Companies::create('Hájek');
    $this->travelTo('2026-11-20 09:00:00 UTC');
    $id = Issuing::draft($company, [Issuing::freeRow()]);
    Issuing::bankAccount($company);
    $preview = Issuing::preview($company, $id, Issuing::terms($company, PaymentMethod::Cashless));

    $result = Issuing::run($company, new IssueDocument($id, 2, $preview->totals->payable, $preview->digest()));
    $document = DocumentDrafts::load($company, $id);

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and([$document->due_date, $document->payment_method])->toBe(['2026-12-04', 'cashless']);
});

it('hotovost zaokrouhlí částku k úhradě na koruny, bezhotovostní platba ne, a způsob platby se zapečetí', function (PaymentMethod $method, int $payable, int $rounding) {
    $company = Companies::create('Hájek');
    // 2 ks po 1 400,49 Kč: 2 800,98 Kč.
    $id = Issuing::draft($company, [Issuing::freeRow(140049)]);
    Issuing::bankAccount($company);

    $result = Issuing::run($company, Issuing::action($company, $id, payment: Issuing::terms($company, $method)));
    $document = DocumentDrafts::load($company, $id);

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and([$document->payment_method, $document->totals['total'], $document->totals['cash_rounding'], $document->totals['payable']])->toBe([$method->value, 280098, $rounding, $payable])
        ->and(CheckConstraints::values('documents_payment_method_check'))->toBe(array_column(PaymentMethod::cases(), 'value'))
        ->and(CompanyContext::run($company->id, fn () => SealChain::firstBreak()))->toBeNull();
})->with([
    'hotovost' => [PaymentMethod::Cash, 280100, 2],
    'bezhotovostně' => [PaymentMethod::Cashless, 280098, 0],
]);

it('jiný způsob platby nebo lhůta, než s jakými řemeslník viděl náhled, neprojde a číslo nespotřebuje', function (int $price, PaymentMethod $seenMethod, PaymentMethod $method, int $days, string $code) {
    $company = Companies::create('Hájek');
    $id = Issuing::draft($company, [Issuing::freeRow($price)]);
    Issuing::bankAccount($company);
    $preview = Issuing::preview($company, $id, Issuing::terms($company, $seenMethod));

    $result = Issuing::run($company, new IssueDocument($id, 2, $preview->totals->payable, $preview->digest(), $method, $days));

    expect($result->rejectionCode('none'))->toBe($code)
        ->and(DocumentDrafts::load($company, $id)->state)->toBe(Document::DRAFT)
        ->and(DocumentDrafts::count($company, 'number_series'))->toBe(0);
})->with([
    // Náhled se lhůtou 14 dní; 140 000 = 1 400 Kč za kus, 140 049 = 1 400,49 Kč.
    'hotovost místo bezhotovostní, částka na koruny stejná' => [140000, PaymentMethod::Cashless, PaymentMethod::Cash, 14, 'preview_changed'],
    'hotovost místo bezhotovostní, částka s haléři' => [140049, PaymentMethod::Cashless, PaymentMethod::Cash, 14, 'total_changed'],
    'bezhotovostní místo hotovosti' => [140000, PaymentMethod::Cash, PaymentMethod::Cashless, 14, 'preview_changed'],
    'jiná lhůta' => [140000, PaymentMethod::Cash, PaymentMethod::Cash, 30, 'preview_changed'],
    'záporná lhůta' => [140000, PaymentMethod::Cash, PaymentMethod::Cash, -1, 'invalid_due_term'],
    'lhůta nad mez' => [140000, PaymentMethod::Cash, PaymentMethod::Cash, PaymentTerms::MAX_DUE_DAYS + 1, 'invalid_due_term'],
]);
