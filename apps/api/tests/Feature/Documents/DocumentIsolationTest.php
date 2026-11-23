<?php

use App\Domain\Documents\Actions\CreateDocumentDraft;
use App\Domain\Documents\Actions\DeleteDocumentDraft;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Document;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;

const DOCUMENT_TABLES = ['number_series', 'documents', 'document_lines'];

it('cizí doklad ani zakázku žádná akce nepřečte ani nezmění: vrátí 404', function (Closure $action) {
    [$a, $b] = Companies::two();
    $id = DocumentDrafts::issuedWithLine($a);
    $job = DocumentDrafts::load($a, $id)->job_id;

    expect(fn () => CompanyActions::run($b, $action($id, $job, DocumentDrafts::job($b))))->toThrow(ModelNotFoundException::class)
        ->and(fn () => DocumentDrafts::load($b, $id))->toThrow(ModelNotFoundException::class)
        ->and(DocumentDrafts::count($b))->toBe(0);
})->with([
    'koncept u cizí zakázky' => [fn ($id, $job) => new CreateDocumentDraft($job, InvoiceType::NAME)],
    'dobropis k cizí faktuře' => [fn ($id, $job, $own) => new CreateDocumentDraft($own, CreditNoteType::NAME, $id)],
    'smazání cizího dokladu' => [fn ($id) => new DeleteDocumentDraft($id, 1)],
]);

it('vystavení nepřečte doklad ani diktát cizí firmy: vrátí 404', function () {
    [$a, $b] = Companies::two();
    $own = DocumentDrafts::create($a);
    $foreign = Issuing::dictation($b, ['r1' => Issuing::freeRow()]);
    $foreignDraft = DocumentDrafts::create($b);

    expect(fn () => Issuing::run($a, new IssueDocument($own, 1, $foreign, [], 280000, str_repeat('0', 64), PaymentMethod::Cash)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => Issuing::run($a, Issuing::input($a, $foreignDraft, Issuing::dictation($a, ['r1' => Issuing::freeRow()]), [], 280000)))->toThrow(ModelNotFoundException::class)
        ->and(DocumentDrafts::load($b, $foreignDraft)->state)->toBe(Document::DRAFT)
        ->and(DocumentDrafts::load($a, $own)->state)->toBe(Document::DRAFT)
        ->and(DocumentDrafts::count($a, 'number_series'))->toBe(0);
});

it('RLS skryje všechny nové tabulky cizí firmě i bez kontextu', function (string $table) {
    [$a, $b] = Companies::two();
    DocumentDrafts::issuedWithLine($a);

    expect(CompanyActions::count($a, $table))->toBe(1)
        ->and(CompanyActions::count($b, $table))->toBe(0)
        ->and(DB::table($table)->count())->toBe(0);
    $rls = DB::selectOne('select relrowsecurity, relforcerowsecurity from pg_class where relname = ?', [$table]);
    expect($rls->relrowsecurity)->toBeTrue()->and($rls->relforcerowsecurity)->toBeTrue();
})->with(DOCUMENT_TABLES);

it('složené klíče odmítnou vazbu na zakázku, řadu, doklad i položku ceníku cizí firmy', function (Closure $statement) {
    [$a, $b] = Companies::two();
    $foreign = DocumentDrafts::issuedWithLine($b);
    $own = DocumentDrafts::create($a);
    DocumentDrafts::addLine($a, $own);
    [$sql, $bindings] = $statement($a, $b, $foreign, $own);

    // Cizí klíč databáze („foreign key constraint“) i trigger položky, který cizí doklad nenajde („Foreign key violation“).
    expect(fn () => CompanyActions::run($a, new RunStatement($sql, $bindings)))->toThrow(QueryException::class, 'oreign key');
})->with([
    'doklad u cizí zakázky' => [fn ($a, $b, $foreign) => [
        "insert into documents (id, company_id, job_id, doc_type) values (?, ?, ?, 'invoice')",
        [(string) Str::uuid7(), $a->id, DocumentDrafts::load($b, $foreign)->job_id],
    ]],
    'číslo z cizí řady' => [fn ($a, $b, $foreign, $own) => [
        'update documents set '.DocumentDrafts::issued(['series_id' => '?', 'number' => '1']).' where id = ?',
        [DocumentDrafts::load($b, $foreign)->series_id, $own],
    ]],
    'odkaz na cizí doklad' => [fn ($a, $b, $foreign, $own) => [
        'update documents set original_document_id = ? where id = ?',
        [$foreign, $own],
    ]],
    'položka u cizího dokladu' => [fn ($a, $b, $foreign) => [
        "insert into document_lines (id, company_id, document_id, position, name, quantity, unit, unit_price, currency, vat_mode, vat_rate_bp, origin) values (gen_random_uuid(), ?, ?, 1, 'Práce', 1, 'hour', 65000, 'CZK', 'non_payer', 0, 'said')",
        [$a->id, $foreign],
    ]],
]);

it('mimo Actions::run nelze měnit data dokladů ani v kontextu správné firmy', function (string $table, string $assignment) {
    $company = Companies::create('Hájek');
    DocumentDrafts::issuedWithLine($company);
    // Koncept: změnu vystaveného dokladu by dřív než RLS odmítl trigger neměnnosti.
    $draft = DocumentDrafts::create($company);
    DocumentDrafts::addLine($company, $draft);

    expect(fn () => CompanyContext::run($company->id, fn () => DB::statement("update {$table} set {$assignment}", $table === 'number_series' ? [] : [$draft])))
        ->toThrow(QueryException::class, 'row-level security');
})->with([
    // Posun o jedna projde triggerem řady, takže odmítne až RLS.
    ['number_series', 'next_no = next_no + 1'],
    ['documents', 'updated_at = now() where id = ?'],
    ['document_lines', "name = 'Změna' where document_id = ?"],
]);

it('bez firemního kontextu nelze vložit řádek do žádné nové tabulky', function (string $table) {
    $company = Companies::create('Hájek');
    DocumentDrafts::issuedWithLine($company);
    $row = CompanyContext::run($company->id, fn () => (array) DB::table($table)->first());
    $row['id'] = (string) Str::uuid7();

    expect(fn () => DB::table($table)->insert($row))->toThrow(QueryException::class);
})->with(DOCUMENT_TABLES);

it('aplikace tabulky dokladů nevyprázdní: TRUNCATE by obešel řádkové pojistky', function (string $table) {
    $company = Companies::create('Hájek');
    DocumentDrafts::issuedWithLine($company);

    expect(fn () => CompanyActions::run($company, new RunStatement("truncate {$table}")))
        ->toThrow(QueryException::class, 'permission denied');
})->with(DOCUMENT_TABLES);
