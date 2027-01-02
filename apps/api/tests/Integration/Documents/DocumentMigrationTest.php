<?php

use App\Domain\Documents\Document;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Quotes\Discount\Kinds\Amount\AmountDiscount;
use App\Domain\Quotes\Discount\Targets\Whole\WholeQuote;
use App\Domain\Units\Unit;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CheckConstraints;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Database\OwnerMigration;
use Tests\Support\Documents\DiscountedInvoices;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Jobs;
use Tests\Support\Quotes;

uses(CleanDatabase::class);

const DOCUMENTS_MIGRATION = '2026_12_30_000000_create_documents';

const INVOICE_DISCOUNT_LINES_MIGRATION = '2027_02_28_090000_invoice_discount_lines';

it('migrace dokladů se nasadí nad existující firmou a zakázkou bez změny jejich dat', function () {
    $company = Companies::create('Hájek');
    $job = DocumentDrafts::job($company);
    $before = Jobs::load($company, $job)->toArray();
    // Odstraní jen prázdné nové tabulky (i s pozdějšími migracemi, které na ně staví), pak nasadí tytéž
    // dopředné migrace na naplněný model.
    OwnerMigration::rollbackFrom(DOCUMENTS_MIGRATION);
    OwnerMigration::restore();

    $id = DocumentDrafts::create($company, job: $job);

    expect(Jobs::load($company, $job)->toArray())->toBe($before)
        ->and(DocumentDrafts::load($company, $id)->state)->toBe(Document::DRAFT)
        ->and(DocumentDrafts::issue($company, $id))->toBe(1);
});

it('výčty v CHECKech dokladů se shodují s kódem', function () {
    // Položka dokladu má stejné původy jako položka nabídky.
    expect(CheckConstraints::values('documents_state_check'))->toBe(Document::STATES)
        // Řádek slevy (#2563) je původ navíc: mezi původy položek, které smí přijít zvenčí, není.
        ->and(CheckConstraints::values('document_lines_origin_check'))->toBe([...QuoteLine::ORIGINS, QuoteLine::DISCOUNT])
        ->and(CheckConstraints::values('document_lines_unit_check'))->toEqualCanonicalizing(Unit::values())
        // Položku ceníku smí nést položka z ceníku a položka s řečenou cenou (#1224).
        ->and(CheckConstraints::values('document_lines_price_list_item_check'))->toBe(['price_list', 'said']);
});

it('CHECK snímku je ověřený i nad řádky, které byly před migrací dne vystavení', function () {
    expect(DB::scalar("select convalidated from pg_constraint where conname = 'documents_snapshot_check'"))->toBeTrue();
});

it('sleva na faktuře jde vrátit a znovu nasadit; s řádky slev na dokladech vrátit nejde', function () {
    $company = Companies::create('Hájek');
    OwnerMigration::down(INVOICE_DISCOUNT_LINES_MIGRATION);
    $without = array_map(fn (array $column) => Schema::connection(Connections::OWNER)->hasColumn(...$column), [['documents', 'discounts'], ['documents', 'quote_id'], ['document_lines', 'line_key'], ['document_lines', 'discounted_line_key'], ['document_lines', 'discount_no'], ['document_lines', 'discount_given']]);
    OwnerMigration::up(INVOICE_DISCOUNT_LINES_MIGRATION);

    $content = Quotes::content()->withDiscounts([new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)]);
    $draft = DiscountedInvoices::draft($company, DiscountedInvoices::acceptedQuote($company, DocumentDrafts::job($company), $content));

    expect($without)->toBe([false, false, false, false, false, false])
        ->and(array_map(fn (array $row) => [$row[3], $row[4]], DiscountedInvoices::rows($company, $draft)))->toBe([['said', 1], ['discount', null]])
        ->and(fn () => OwnerMigration::down(INVOICE_DISCOUNT_LINES_MIGRATION))->toThrow(RuntimeException::class, 'Doklady mají řádky slev')
        ->and(Schema::connection(Connections::OWNER)->hasColumn('documents', 'discounts'))->toBeTrue();
});

it('řádek slevy na dokladu má zápornou cenu a ví, kolik ze které slevy dal; klíč řádku nenese', function (string $set, string $constraint) {
    $company = Companies::create('Hájek');
    $content = Quotes::content()->withDiscounts([new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)]);
    $draft = DiscountedInvoices::draft($company, DiscountedInvoices::acceptedQuote($company, DocumentDrafts::job($company), $content));

    $update = fn () => CompanyActions::run($company, new RunStatement("update document_lines set {$set} where document_id = ? and origin = 'discount'", [$draft]));

    expect($update)->toThrow(QueryException::class, $constraint);
})->with([
    'kladná cena' => ['unit_price = 100', 'document_lines_discount_check'],
    'klíč řádku' => ['line_key = 7', 'document_lines_discount_check'],
    'klíč položky, na kterou je sleva, u položky' => ["origin = 'said', unit_price = 100, discount_no = null, discount_given = null, discounted_line_key = 1", 'document_lines_discounted_line_key_check'],
    'kolik řádek ze slevy dal, bez toho, ze které' => ['discount_no = null', 'document_lines_discount_given_check'],
    'řádek, který ze slevy nic nedal' => ['discount_given = 0', 'document_lines_discount_given_check'],
    'díl slevy u položky' => ["origin = 'said', unit_price = 100", 'document_lines_discount_given_check'],
]);
