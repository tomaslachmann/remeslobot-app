<?php

use App\Domain\Company\Company;
use App\Domain\Documents\Seal\SealChain;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;

uses(CleanDatabase::class);

/*
 * Změněný nebo chybějící doklad v řetězu → ověření pečetí selže (tabulka testů #48). Aplikace vystavený doklad
 * změnit nemůže, proto ho tu mění vlastník databáze s vypnutými triggery neměnnosti, jako zásah mimo aplikaci.
 */

/** Faktura z diktátu, dobropis k ní a další faktura: tři doklady v řetězu firmy. Vrátí jejich ID v pořadí řetězu. */
function sealedChain(Company $company): array
{
    $job = DocumentDrafts::job($company);
    $invoice = DocumentDrafts::create($company, job: $job);
    expect(Issuing::issue($company, ['r1' => Issuing::freeRow()], $invoice)->ok())->toBeTrue();
    $creditNote = DocumentDrafts::create($company, CreditNoteType::NAME, $job, $invoice);
    DocumentDrafts::issue($company, $creditNote);

    return [$invoice, $creditNote, DocumentDrafts::issuedWithLine($company)];
}

/** Zásah do dat mimo aplikaci: příkaz vlastníka databáze bez triggerů neměnnosti. */
function tamperWithDocuments(string $sql, array $bindings): void
{
    $owner = DB::connection(Connections::OWNER);
    $owner->statement('alter table documents disable trigger document_immutable');
    $owner->statement('alter table document_lines disable trigger document_line_immutable');
    try {
        expect($owner->affectingStatement($sql, $bindings))->toBeGreaterThan(0);
    } finally {
        $owner->statement('alter table documents enable trigger document_immutable');
        $owner->statement('alter table document_lines enable trigger document_line_immutable');
    }
}

function firstSealBreak(Company $company): ?array
{
    return CompanyContext::run($company->id, fn () => SealChain::firstBreak());
}

it('řetěz pečetí vystavených dokladů sedí a každá pečeť odkazuje na předchozí', function () {
    [$a, $b] = Companies::two();
    $chain = sealedChain($a);
    DocumentDrafts::issuedWithLine($b);
    $documents = array_map(fn (string $id) => DocumentDrafts::load($a, $id), $chain);

    expect(firstSealBreak($a))->toBeNull()
        ->and(firstSealBreak($b))->toBeNull()
        ->and(array_map(fn ($document) => $document->seal_no, $documents))->toBe([1, 2, 3])
        ->and(array_map(fn ($document) => $document->prev_seal_hash, $documents))->toBe([null, $documents[0]->seal_hash, $documents[1]->seal_hash])
        // Řetěz je po firmách: první doklad druhé firmy na nic neodkazuje.
        ->and(DocumentDrafts::load($b, CompanyContext::run($b->id, fn () => DB::table('documents')->value('id')))->prev_seal_hash)->toBeNull()
        ->and(count(array_unique(array_map(fn ($document) => $document->seal_hash, $documents))))->toBe(3);
});

it('změněný doklad v řetězu ověření pečetí najde', function (string $sql) {
    $company = Companies::create('Hájek');
    $chain = sealedChain($company);

    tamperWithDocuments($sql, [$chain[1]]);

    expect(firstSealBreak($company))->toBe(['reason' => SealChain::CHANGED, 'seal_no' => 2, 'document_id' => $chain[1]]);
})->with([
    'součty' => ["update documents set totals = jsonb_set(totals, '{payable}', '1') where id = ?"],
    'odběratel' => ["update documents set buyer_snapshot = jsonb_set(buyer_snapshot, '{name}', '\"Jiný\"') where id = ?"],
    'DIČ odběratele' => ["update documents set buyer_snapshot = jsonb_set(buyer_snapshot, '{dic}', '\"CZ99999999\"') where id = ?"],
    'adresa odběratele' => ["update documents set buyer_snapshot = jsonb_set(buyer_snapshot, '{address,city}', '\"Jinde\"') where id = ?"],
    'dodavatel' => ["update documents set supplier_snapshot = jsonb_set(supplier_snapshot, '{ico}', '\"87654321\"') where id = ?"],
    'účet dodavatele' => ["update documents set supplier_snapshot = jsonb_set(supplier_snapshot, '{bank_account}', '{\"number\": \"123/0600\", \"iban\": \"CZ9106000000000000000123\"}') where id = ?"],
    'den plnění' => ['update documents set taxable_date = taxable_date + 1 where id = ?'],
    'den vystavení' => ['update documents set issue_date = issue_date + 1 where id = ?'],
    'splatnost' => ['update documents set due_date = due_date + 1 where id = ?'],
    // Bezhotovostní doklad musí nést účet (`documents_cashless_bank_account_check`), takže zásah mění obojí.
    'způsob platby' => ["update documents set payment_method = 'cashless', supplier_snapshot = jsonb_set(supplier_snapshot, '{bank_account}', '{\"number\": \"123/0600\", \"iban\": \"CZ9106000000000000000123\"}') where id = ?"],
    'okamžik vystavení' => ["update documents set issued_at = issued_at - interval '1 second' where id = ?"],
    'opravovaný doklad' => ['update documents set original_document_id = null, correction_reason = null where id = ?'],
    'důvod opravy' => ["update documents set correction_reason = 'Jiný důvod' where id = ?"],
    'číslo' => ['update documents set number = number + 10 where id = ?'],
    'základ ceny' => ["update documents set price_basis = 'gross' where id = ?"],
    'název položky' => ["update document_lines set name = 'Jiná práce' where document_id = ?"],
    'jednotka položky' => ["update document_lines set unit = 'hour' where document_id = ?"],
    'sazba položky' => ['update document_lines set vat_rate_bp = 1200 where document_id = ?'],
    'režim DPH položky' => ["update document_lines set vat_mode = 'exempt' where document_id = ?"],
    'kód sazby položky' => ["update document_lines set vat_code = 'reduced' where document_id = ?"],
    'původ položky' => ["update document_lines set origin = 'measurement' where document_id = ?"],
    'pořadí položky' => ['update document_lines set position = position + 1 where document_id = ?'],
    'cena položky' => ['update document_lines set unit_price = unit_price + 1 where document_id = ?'],
    'množství položky' => ['update document_lines set quantity = quantity + 1 where document_id = ?'],
    'smazaná položka' => ['delete from document_lines where document_id = ?'],
    // Položka dobropisu přesměrovaná na jinou položku opravované faktury, než kterou opravovala.
    'opravená položka' => ['update document_lines set corrected_line_id = (select other.id from document_lines other join documents credit on credit.id = document_lines.document_id where other.document_id = credit.original_document_id limit 1) where document_id = ?'],
]);

it('chybějící doklad v řetězu ověření pečetí najde', function () {
    $company = Companies::create('Hájek');
    $chain = sealedChain($company);

    // Doklad uprostřed řetězu nepustí smazat ani vlastník: další doklad odkazuje na jeho pečeť.
    expect(fn () => tamperWithDocuments('delete from documents where id = ?', [$chain[1]]))->toThrow(QueryException::class, 'foreign key')
        // Ani jeho pečeť nejde přepsat.
        ->and(fn () => tamperWithDocuments("update documents set seal_hash = repeat('b', 64) where id = ?", [$chain[1]]))->toThrow(QueryException::class, 'foreign key');
    expect(firstSealBreak($company))->toBeNull();

    // Poslední doklad na sebe odkaz nemá, ale číselné řady vydaly o číslo víc, než je dokladů.
    tamperWithDocuments('delete from document_lines where document_id = ?', [$chain[2]]);
    tamperWithDocuments('delete from documents where id = ?', [$chain[2]]);

    expect(firstSealBreak($company))->toBe(['reason' => SealChain::MISSING, 'seal_no' => 3, 'document_id' => null]);
});
