<?php

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Seal\Seal;
use App\Domain\Documents\Seal\SealChain;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\PriceList\Check\PriceListCheck;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Actions\SetRawTimezone;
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

it('vystavení dá konceptu číslo, položky a součty z náhledu, snapshot stran a pečeť', function () {
    $company = Companies::create('Hájek');
    $vinyl = PriceList::confirmedItem($company);
    $id = DocumentDrafts::create($company);
    $dictation = Issuing::dictation($company, ['r1' => Issuing::listedRow($vinyl), 'r2' => Issuing::freeRow()]);
    $preview = Issuing::preview($company, $dictation);

    $result = Issuing::run($company, Issuing::action($company, $id, $dictation, $preview));
    $document = DocumentDrafts::load($company, $id);

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and($preview->totals->payable)->toBe(980000)
        ->and($result->data)->toMatchArray(['document_id' => $id, 'version' => 2, 'number' => 1, 'year' => $company->today()->year, 'seal_hash' => $document->seal_hash])
        ->and([$document->state, $document->number, $document->version, $document->seal_no, $document->prev_seal_hash])->toBe([Document::ISSUED, 1, 2, 1, null])
        ->and($document->seal_hash)->toMatch('/^[0-9a-f]{64}$/')
        ->and([$document->taxable_date, $document->price_basis])->toBe([(string) $company->today(), 'net'])
        // Součty jsou přesně ty z náhledu, nic se nepočítá znovu jinak.
        ->and($document->totals)->toEqual($preview->totals->toArray())
        ->and($document->supplier_snapshot)->toMatchArray(['name' => 'Hájek', 'vat_payer' => false])
        ->and($document->buyer_snapshot)->toEqual(['person_id' => Jobs::load($company, $document->job_id)->customer_person_id, 'name' => 'Jan Novák'])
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

    $result = Issuing::issue($company, ['r1' => Issuing::listedRow($vinyl, said: 38000)], $id);

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and(documentLines($company, $id)[0])->toMatchArray(['unit_price' => 38000, 'origin' => 'said', 'price_list_item_id' => $vinyl])
        ->and(DocumentDrafts::load($company, $id)->totals['payable'])->toBe(760000)
        ->and(PriceList::load($company, $vinyl)->unit_price)->toBe(35000);
});

it('cena za celý řádek je na dokladu jedna položka paušálem, jak ji spočítal náhled', function () {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::create($company);

    $result = Issuing::issue($company, ['r1' => [...Issuing::freeRow(), 'price' => PreviewBlocks::price(500000, 'per_line')]], $id);

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and(documentLines($company, $id)[0])->toMatchArray(['quantity' => '1.000', 'unit' => 'lump_sum', 'unit_price' => 500000])
        ->and(DocumentDrafts::load($company, $id)->totals['payable'])->toBe(500000);
});

it('změna ceníku mezi náhledem a vystavením skončí otázkou a doklad nevznikne; nové vystavení z nového náhledu projde', function () {
    $company = Companies::create('Hájek');
    $vinyl = PriceList::confirmedItem($company);
    $id = DocumentDrafts::create($company);
    $dictation = Issuing::dictation($company, ['r1' => Issuing::listedRow($vinyl)]);
    $seen = Issuing::preview($company, $dictation);
    PriceList::changePrice($company, $vinyl, 38000);

    $asked = Issuing::run($company, Issuing::action($company, $id, $dictation, $seen));

    expect($asked->outcome)->toBe(Outcome::Rejected)
        ->and($asked->rejectionCode('none'))->toBe(PriceListCheck::CHANGED)
        ->and($asked->reason)->toContain('Počítat novou cenou?')
        ->and(DocumentDrafts::load($company, $id)->state)->toBe(Document::DRAFT)
        ->and(DocumentDrafts::count($company, 'number_series'))->toBe(0)
        ->and(DocumentDrafts::count($company, 'document_lines'))->toBe(0);

    // „Ano, počítat novou cenou“: vstup z nového náhledu, tedy nová cena ceníku i nová částka k úhradě.
    $again = Issuing::run($company, Issuing::action($company, $id, $dictation));

    expect($again->ok())->toBeTrue($again->reason ?? '')
        ->and($again->data['number'])->toBe(1)
        ->and(DocumentDrafts::load($company, $id)->totals['payable'])->toBe(760000);
});

it('stará částka s novou cenou ceníku neprojde: řemeslník schvaluje částku, kterou viděl', function () {
    $company = Companies::create('Hájek');
    $vinyl = PriceList::confirmedItem($company);
    $id = DocumentDrafts::create($company);
    $dictation = Issuing::dictation($company, ['r1' => Issuing::listedRow($vinyl)]);
    $seen = Issuing::preview($company, $dictation);
    PriceList::changePrice($company, $vinyl, 38000);
    $action = Issuing::input($company, $id, $dictation, [['row_id' => 'r1', 'item_id' => $vinyl, 'unit_price' => 38000]], $seen->totals->payable);

    $result = Issuing::run($company, $action);

    expect($result->rejectionCode('none'))->toBe('total_changed')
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

it('jiný rozpis při stejné částce k úhradě neprojde: řemeslník schvaluje i základ a DPH, které viděl', function (string $change, string $code) {
    $company = Companies::create('Hájek');
    $vinyl = grossPayerWithItem($company);
    $id = DocumentDrafts::create($company);
    $dictation = Issuing::dictation($company, ['r1' => Issuing::listedRow($vinyl)]);
    $seen = Issuing::preview($company, $dictation);
    $action = Issuing::action($company, $id, $dictation, $seen);
    // Mezi náhledem a schválením se změní sazba položky, její název nebo plátcovství firmy; cena ceníku zůstává.
    CompanyActions::run($company, new RunStatement($change));

    $result = Issuing::run($company, $action);

    expect($seen->totals->payable)->toBe(700000)
        ->and($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->rejectionCode('none'))->toBe($code)
        ->and(DocumentDrafts::load($company, $id)->state)->toBe(Document::DRAFT)
        ->and(DocumentDrafts::count($company, 'number_series'))->toBe(0);
})->with([
    // U cen s DPH je částka k úhradě na sazbě nezávislá: 7 000 Kč zůstává, mění se základ a DPH.
    'jiná sazba položky ceníku' => ["update price_list_items set vat_code = 'reduced'", 'preview_changed'],
    'jiný název položky ceníku' => ["update price_list_items set name = 'Pokládka koberce'", 'preview_changed'],
    // Sazba položky k plátcovství nesedí, řádek nejde spočítat.
    'firma přestala být plátce' => ['update companies set vat_payer = false', 'document_incomplete'],
]);

it('rozpis, který se nezměnil, plátci s cenami s DPH projde a doklad nese základ a DPH z náhledu', function () {
    $company = Companies::create('Hájek');
    $vinyl = grossPayerWithItem($company);
    $id = DocumentDrafts::create($company);

    $result = Issuing::issue($company, ['r1' => Issuing::listedRow($vinyl)], $id);
    $document = DocumentDrafts::load($company, $id);

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and([$document->price_basis, $document->totals['payable'], $document->totals['vat'], $document->supplier_snapshot['vat_payer']])->toBe(['gross', 700000, 121488, true])
        ->and(documentLines($company, $id)[0])->toMatchArray(['vat_code' => 'standard', 'vat_mode' => 'standard', 'vat_rate_bp' => 2100]);
});

it('vystavení odmítne diktát pro jiného zákazníka, než má zakázka konceptu', function () {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::create($company);
    $customer = Jobs::load($company, DocumentDrafts::load($company, $id)->job_id)->customer_person_id;
    $other = Jobs::load($company, DocumentDrafts::job($company))->customer_person_id;
    $foreign = Issuing::dictation($company, ['r1' => Issuing::freeRow()], who: $other);

    $rejected = Issuing::run($company, Issuing::action($company, $id, $foreign));

    expect($rejected->rejectionCode('none'))->toBe('dictation_job_mismatch')
        ->and(DocumentDrafts::load($company, $id)->state)->toBe(Document::DRAFT)
        ->and(DocumentDrafts::count($company, 'number_series'))->toBe(0)
        ->and(Issuing::run($company, Issuing::action($company, $id, Issuing::dictation($company, ['r1' => Issuing::freeRow()], who: $customer)))->ok())->toBeTrue();
});

it('řádek s řečenou cenou se při změně ceníku neptá', function () {
    $company = Companies::create('Hájek');
    $vinyl = PriceList::confirmedItem($company);
    $id = DocumentDrafts::create($company);
    $dictation = Issuing::dictation($company, ['r1' => Issuing::listedRow($vinyl, said: 38000)]);
    $seen = Issuing::preview($company, $dictation);
    PriceList::changePrice($company, $vinyl, 40000);

    $result = Issuing::run($company, Issuing::action($company, $id, $dictation, $seen));

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and(documentLines($company, $id)[0])->toMatchArray(['unit_price' => 38000, 'origin' => 'said', 'price_list_item_id' => $vinyl]);
});

it('vystavení odmítne vstup, který nesedí s náhledem, a číslo nespotřebuje', function (Closure $arrange, string $code) {
    $company = Companies::create('Hájek');
    $vinyl = PriceList::confirmedItem($company);
    $id = DocumentDrafts::create($company);

    $result = Issuing::run($company, $arrange($company, $id, $vinyl));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->rejectionCode('none'))->toBe($code)
        ->and(DocumentDrafts::load($company, $id)->state)->toBe(Document::DRAFT)
        ->and(DocumentDrafts::count($company, 'document_lines'))->toBe(0)
        ->and(DocumentDrafts::take($company))->toBe(1);
})->with([
    'řádek z ceníku bez ceny z náhledu' => [fn ($company, $id, $vinyl) => Issuing::input($company, $id, Issuing::dictation($company, ['r1' => Issuing::listedRow($vinyl)]), [], 700000), 'preview_changed'],
    'cena z náhledu u řádku, který ji nemá' => [fn ($company, $id, $vinyl) => Issuing::input($company, $id, Issuing::dictation($company, ['r1' => Issuing::freeRow()]), [['row_id' => 'r1', 'item_id' => $vinyl, 'unit_price' => 35000]], 280000), 'preview_changed'],
    'dvě ceny jednoho řádku' => [fn ($company, $id, $vinyl) => Issuing::input($company, $id, Issuing::dictation($company, ['r1' => Issuing::listedRow($vinyl)]), [['row_id' => 'r1', 'item_id' => $vinyl, 'unit_price' => 35000], ['row_id' => 'r1', 'item_id' => $vinyl, 'unit_price' => 35000]], 700000), 'invalid_list_prices'],
    'jiná částka k úhradě' => [fn ($company, $id) => Issuing::input($company, $id, Issuing::dictation($company, ['r1' => Issuing::freeRow()]), [], 280001), 'total_changed'],
    'položka mimo ceník' => [fn ($company, $id) => Issuing::input($company, $id, Issuing::dictation($company, ['r1' => Issuing::freeRow()]), [['row_id' => 'r1', 'item_id' => '019a0000-0000-7000-8000-00000000dead', 'unit_price' => 35000]], 280000), PriceListCheck::STALE],
    'řádek, který nejde spočítat' => [fn ($company, $id) => Issuing::input($company, $id, Issuing::dictation($company, ['r1' => Issuing::freeRow(), 'r2' => ['item' => PreviewBlocks::free('lišta')]]), [], 280000), 'document_incomplete'],
    'volná položka bez jednotky' => [fn ($company, $id) => Issuing::input($company, $id, Issuing::dictation($company, ['r1' => array_diff_key(Issuing::freeRow(), ['unit' => true])]), [], 280000), 'invalid_document_line'],
    'diktát čeká na odpověď' => [fn ($company, $id) => Issuing::input($company, $id, Issuing::dictation($company, ['r1' => Issuing::freeRow()], [['slot' => 'who', 'question' => 'Komu?']]), [], 280000), 'dictation_not_ready'],
    'diktát ještě běží' => [fn ($company, $id) => Issuing::input($company, $id, Issuing::dictation($company, ['r1' => Issuing::freeRow()], null), [], 280000), 'dictation_not_ready'],
]);

it('vystavení chce podpis zařízení, platnou verzi a koncept', function () {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::create($company);
    $dictation = Issuing::dictation($company, ['r1' => Issuing::freeRow()]);

    expect(Issuing::run($company, Issuing::action($company, $id, $dictation), signature: null)->outcome)->toBe(Outcome::RejectedSignature)
        ->and(Issuing::run($company, Issuing::action($company, $id, $dictation, version: 2))->outcome)->toBe(Outcome::Conflict)
        ->and(DocumentDrafts::load($company, $id)->state)->toBe(Document::DRAFT)
        ->and(Issuing::run($company, Issuing::action($company, $id, $dictation))->ok())->toBeTrue()
        // Podruhé už ne: verze se vystavením posunula a vystavený doklad se nevystavuje.
        ->and(Issuing::run($company, Issuing::action($company, $id, $dictation))->outcome)->toBe(Outcome::Conflict)
        ->and(Issuing::run($company, Issuing::action($company, $id, $dictation, version: 2))->rejectionCode('none'))->toBe('document_already_issued')
        ->and(DocumentDrafts::count($company, 'number_series'))->toBe(1)
        ->and(DocumentDrafts::take($company))->toBe(2);
});

it('dobropis akce vystavení z diktátu nevystaví', function () {
    $company = Companies::create('Hájek');
    $job = DocumentDrafts::job($company);
    $invoice = DocumentDrafts::create($company, job: $job);
    DocumentDrafts::issue($company, $invoice);
    $creditNote = DocumentDrafts::create($company, CreditNoteType::NAME, $job, $invoice);

    $result = Issuing::run($company, Issuing::action($company, $creditNote, Issuing::dictation($company, ['r1' => Issuing::freeRow()])));

    expect($result->rejectionCode('none'))->toBe('corrective_document_not_supported')
        ->and(DocumentDrafts::load($company, $creditNote)->state)->toBe(Document::DRAFT);
});

it('náhled počítaný k jinému dni, než je den plnění z okamžiku vystavení, se nepřevezme', function () {
    $company = Companies::create('Hájek');
    $customer = Jobs::load($company, DocumentDrafts::job($company))->customer_person_id;
    $dictation = Issuing::dictation($company, ['r1' => Issuing::freeRow()]);
    $digest = Issuing::digest($company, Issuing::preview($company, $dictation));
    $content = fn (DateTimeInterface $issuedAt) => CompanyContext::run($company->id, fn () => DocumentContent::fromDictation($dictation, $customer, $issuedAt, [], 280000, $digest));

    // Okamžik vystavení je včera firmy, náhled ale počítá sazby ke dnešku.
    expect(fn () => $content(now()->subDay()))->toThrow(fn (Rejection $rejection) => expect($rejection->reasonCode)->toBe('preview_changed'))
        ->and((string) $content(now())->taxableDate)->toBe((string) $company->today());
});

it('otisk náhledu váže i součty a rozpis, ne jen položky', function () {
    $content = DocumentDrafts::content();
    $other = DocumentTotals::compute([new LineItem('20.000', 35001, 'non_payer')], 'net', $content->taxableDate, PaymentMethod::Cashless, new VatRateSchedule([]));

    expect((new DocumentContent($content->lines, $other, $content->priceBasis, $content->taxableDate))->digest())->not->toBe($content->digest())
        ->and((new DocumentContent($content->lines, $content->totals, 'gross', $content->taxableDate))->digest())->not->toBe($content->digest())
        ->and(DocumentDrafts::content()->digest())->toBe($content->digest());
});

it('okamžik vystavení je na celé sekundy, takže pečeť sedí s tím, co drží databáze', function () {
    $company = Companies::create('Hájek');
    $this->travelTo('2026-11-05 12:00:00.700000 UTC');

    $result = Issuing::issue($company, ['r1' => Issuing::freeRow()]);

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and(DocumentDrafts::load($company, $result->data['document_id'])->issued_at->format('Y-m-d H:i:s.u'))->toBe('2026-11-05 12:00:00.000000')
        ->and(CompanyContext::run($company->id, fn () => SealChain::firstBreak()))->toBeNull();
});

it('pečeť dokladu závisí na pečeti předchozího dokladu', function () {
    $company = Companies::create('Hájek');
    $document = DocumentDrafts::load($company, DocumentDrafts::issuedWithLine($company));
    $hash = fn (?string $previous) => CompanyContext::run($company->id, fn () => Seal::hash([
        'id' => $document->id, 'doc_type' => $document->doc_type, 'year' => $company->today()->year, 'number' => $document->number, 'issued_at' => $document->issued_at,
        'taxable_date' => $document->taxable_date, 'issue_date' => $document->issue_date, 'price_basis' => $document->price_basis, 'original_document_id' => null,
        'supplier_snapshot' => $document->supplier_snapshot, 'buyer_snapshot' => $document->buyer_snapshot, 'totals' => $document->totals, 'seal_no' => $document->seal_no,
    ], $previous));

    expect($hash(null))->toBe($document->seal_hash)
        ->and($hash(str_repeat('a', 64)))->not->toBe($document->seal_hash);
});

it('rok řady i den vystavení jsou z okamžiku vystavení v časovém pásmu firmy, ne v UTC', function () {
    $company = Companies::create('Hájek');

    // 31. 12. ve 23:30 pražského času: řada starého roku.
    $this->travelTo('2026-12-31 22:30:00 UTC');
    $old = Issuing::issue($company, ['r1' => Issuing::freeRow()]);
    // 1. 1. v 00:30 pražského času je v UTC ještě 31. 12.: řada nového roku začíná jedničkou.
    $this->travelTo('2026-12-31 23:30:00 UTC');
    $new = Issuing::issue($company, ['r1' => Issuing::freeRow()]);
    $again = Issuing::issue($company, ['r1' => Issuing::freeRow()]);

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
    $id = Issuing::issue($company, ['r1' => Issuing::freeRow()])->data['document_id'];

    CompanyActions::run($company, new SetRawTimezone('UTC'));

    expect(DocumentDrafts::load($company, $id)->issue_date)->toBe('2026-11-05')
        ->and(CompanyContext::run($company->id, fn () => SealChain::firstBreak()))->toBeNull();
});
