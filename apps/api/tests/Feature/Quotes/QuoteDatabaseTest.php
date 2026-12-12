<?php

use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteLine;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Quotes;

it('databáze nedovolí změnit ani smazat odeslanou verzi nebo její položky', function (string $sql) {
    $company = Companies::create('Hájek');
    $id = Quotes::create($company);
    Quotes::run($company, SendQuote::direct($id, 1));
    $revision = Quotes::revision($company, $id);

    expect(fn () => CompanyActions::run($company, new RunStatement($sql, [$revision->id])))
        ->toThrow(QueryException::class, 'immutable');
})->with([
    'součty' => ["update quote_revisions set totals = '{}' where id = ?"],
    'základ ceny' => ["update quote_revisions set price_basis = 'gross' where id = ?"],
    'platnost' => ["update quote_revisions set valid_until = '2027-01-01' where id = ?"],
    'odemčení' => ['update quote_revisions set sent_at = null where id = ?'],
    'smazání verze' => ['delete from quote_revisions where id = ?'],
    'název položky' => ["update quote_lines set name = 'Přepsáno' where revision_id = ?"],
    'cena položky' => ['update quote_lines set unit_price = 0 where revision_id = ?'],
    'smazání položky' => ['delete from quote_lines where revision_id = ?'],
    'nová položka' => ['insert into quote_lines select gen_random_uuid(), company_id, revision_id, position + 1, name, quantity, unit, unit_price, currency, vat_code, vat_mode, vat_rate_bp, origin from quote_lines where revision_id = ?'],
]);

it('ani položku konceptu nelze přesunout do odeslané verze nebo naopak', function (bool $fromSent) {
    $company = Companies::create('Hájek');
    $id = Quotes::create($company);
    $sent = Quotes::revision($company, $id)->id;
    Quotes::run($company, SendQuote::direct($id, 1));
    CompanyActions::run($company, new EditQuote($id, 2, Quotes::content('Nová')));
    $draft = Quotes::revision($company, $id)->id;
    $bindings = $fromSent ? [$draft, $sent] : [$sent, $draft];

    expect(fn () => CompanyActions::run($company, new RunStatement('update quote_lines set revision_id = ? where revision_id = ?', $bindings)))
        ->toThrow(QueryException::class, 'identity_is_immutable');
})->with([true, false]);

it('nová verze musí začít jako koncept a nelze ji přečíslovat nebo přepojit', function () {
    $company = Companies::create('Hájek');
    $id = Quotes::create($company);
    $revision = Quotes::revision($company, $id)->id;

    expect(fn () => CompanyActions::run($company, new RunStatement('update quote_revisions set revision_no = 3 where id = ?', [$revision])))
        ->toThrow(QueryException::class, 'identity_is_immutable');
    expect(fn () => CompanyActions::run($company, new RunStatement("insert into quote_revisions (id, company_id, quote_id, revision_no, price_basis, currency, taxable_date, payment_method, totals, sent_at) values (?, ?, ?, 2, 'net', 'CZK', '2026-11-05', 'cashless', '{}', now())", [(string) Str::uuid7(), $company->id, $id])))
        ->toThrow(QueryException::class, 'must_start_as_draft');
});

it('databáze drží pořadí a pevný seznam jednotek i původů', function (string $assignment) {
    $company = Companies::create('Hájek');
    $id = Quotes::create($company);
    $revision = Quotes::revision($company, $id)->id;

    expect(fn () => CompanyActions::run($company, new RunStatement("update quote_lines set {$assignment} where revision_id = ?", [$revision])))
        ->toThrow(QueryException::class, 'check constraint');
})->with(["unit = 'bm'", "origin = 'invented'", 'position = 0']);

it('cena položky drží mez ceníku ±(2^53 − 1), aby prošla JSON a klientem', function () {
    $company = Companies::create('Hájek');
    $id = Quotes::create($company);
    $revision = Quotes::revision($company, $id)->id;
    $set = fn (string $price) => CompanyActions::run($company, new RunStatement("update quote_lines set unit_price = {$price} where revision_id = ?", [$revision]));

    expect($set('9007199254740991')->ok())->toBeTrue()
        ->and($set('-9007199254740991')->ok())->toBeTrue()
        ->and(fn () => $set('9007199254740992'))->toThrow(QueryException::class, 'quote_lines_unit_price_check')
        ->and(fn () => $set('-9007199254740992'))->toThrow(QueryException::class, 'quote_lines_unit_price_check');
});

it('verze nabídky má ve firmě jedinečné číslo', function () {
    $company = Companies::create('Hájek');
    $id = Quotes::create($company);
    // Odeslaná verze 1: druhá verze 1 narazí jen na jedinečné číslo, ne na jediný koncept.
    Quotes::run($company, SendQuote::direct($id, 1));
    expect(fn () => CompanyActions::run($company, new RunStatement("insert into quote_revisions (id, company_id, quote_id, revision_no, price_basis, currency, taxable_date, payment_method, totals) values (?, ?, ?, 1, 'net', 'CZK', '2026-11-05', 'cashless', '{}')", [(string) Str::uuid7(), $company->id, $id])))
        ->toThrow(QueryException::class, 'unique constraint');
});

it('nabídka má nejvýš jeden koncept', function () {
    $company = Companies::create('Hájek');
    $id = Quotes::create($company);

    expect(fn () => CompanyActions::run($company, new RunStatement("insert into quote_revisions (id, company_id, quote_id, revision_no, price_basis, currency, taxable_date, payment_method, totals) values (?, ?, ?, 2, 'net', 'CZK', '2026-11-05', 'cashless', '{}')", [(string) Str::uuid7(), $company->id, $id])))
        ->toThrow(QueryException::class, 'quote_revisions_one_draft');
});

it('databáze neodešle verzi bez položek', function () {
    $company = Companies::create('Hájek');
    $id = Quotes::create($company);
    $revision = Quotes::revision($company, $id)->id;
    CompanyActions::run($company, new RunStatement('delete from quote_lines where revision_id = ?', [$revision]));

    expect(fn () => CompanyActions::run($company, new RunStatement('update quote_revisions set sent_at = now() where id = ?', [$revision])))
        ->toThrow(QueryException::class, 'quote_lines_required');
});

it('aplikace tabulky nabídky nevyprázdní: TRUNCATE by obešel řádkové pojistky', function (string $table) {
    $company = Companies::create('Hájek');
    Quotes::create($company);

    // Každá tabulka zvlášť a bez `cascade`: kaskáda by selhala na první tabulce bez práva a právo
    // na ostatních by neověřila. PostgreSQL kontroluje právo dřív než cizí klíče.
    expect(fn () => CompanyActions::run($company, new RunStatement("truncate {$table}")))
        ->toThrow(QueryException::class, 'permission denied');
})->with(['quotes', 'quote_revisions', 'quote_lines']);

it('každá položka uchovává původ i při vytvoření další verze', function () {
    $company = Companies::create('Hájek');
    $id = Quotes::create($company);
    $data = json_decode(file_get_contents(__DIR__.'/../../Fixtures/DocumentTotals/non-payer.json'), true, flags: JSON_THROW_ON_ERROR);
    foreach (QuoteLine::ORIGINS as $origin) {
        $version = Quotes::load($company, $id)->version;
        Quotes::run($company, SendQuote::direct($id, $version));
        CompanyActions::run($company, new EditQuote($id, $version + 1, Quotes::fixture($data['input'], $origin)));
        expect(Quotes::lines($company, $id)[0]['origin'])->toBe($origin);
    }
});
