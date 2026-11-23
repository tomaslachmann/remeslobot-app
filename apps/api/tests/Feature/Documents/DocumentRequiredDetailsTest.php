<?php

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Documents\Document;
use App\Domain\Documents\Snapshot\RequiredDetails;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Povinné údaje stran při vystavení (#48): bez jména, sídla a IČO dodavatele, u plátce bez jeho DIČ, a bez jména
 * odběratele doklad nevznikne. Odmítnutí přijde dřív, než se posune řada, a nic se nezapečetí.
 */

/** Koncept firmy s údaji pro doklady, kterým přiřazení `$assignment` nad `companies` něco vezme. */
function draftWithCompanyChange(Company $company, string $assignment): string
{
    $draft = DocumentDrafts::create($company);
    CompanyActions::run($company, new RunStatement("update companies set {$assignment} where id = ?", [$company->id]));

    return $draft;
}

it('chybějící údaj dodavatele odmítne vystavení vlastním kódem, než se posune řada, a nic nezapečetí', function (string $assignment, string $code) {
    $company = Companies::create('Hájek');
    $draft = draftWithCompanyChange($company, $assignment);

    $result = CompanyActions::run($company, new IssueDocumentContent($draft));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->rejectionCode('none'))->toBe($code)
        ->and(DocumentDrafts::load($company, $draft)->state)->toBe(Document::DRAFT)
        ->and(DocumentDrafts::load($company, $draft)->seal_no)->toBeNull()
        ->and(DocumentDrafts::count($company, 'number_series'))->toBe(0)
        ->and(DocumentDrafts::count($company, 'document_lines'))->toBe(0);
})->with([
    'jméno dodavatele prázdné' => ["name = ' '", 'supplier_name_missing'],
    'jméno dodavatele jen pevná mezera (NBSP)' => ["name = E'\\u00A0'", 'supplier_name_missing'],
    'bez IČO' => ['ico = null', 'supplier_ico_missing'],
    'bez čísla domu' => ['address_building_number = null', 'supplier_address_missing'],
    'bez obce' => ['address_city = null', 'supplier_address_missing'],
    'bez PSČ' => ["address_postal_code = ''", 'supplier_address_missing'],
    'bez státu' => ['address_country = null', 'supplier_address_missing'],
    'plátce bez DIČ' => ['vat_payer = true, dic = null', 'supplier_vat_id_missing'],
]);

it('odmítnutí nese všechny chybějící údaje najednou, aby se parťák doptal na všechny', function () {
    $company = Companies::create('Hájek');
    $draft = draftWithCompanyChange($company, 'ico = null, address_city = null, vat_payer = true, dic = null');

    $result = CompanyActions::run($company, new IssueDocumentContent($draft));

    expect($result->rejectionCode('none'))->toBe('supplier_address_missing')
        ->and($result->data['missing'] ?? null)->toBe(['supplier_address_missing', 'supplier_ico_missing', 'supplier_vat_id_missing']);
});

it('odběratel bez jména vystavení odmítne', function () {
    $company = Companies::create('Hájek');
    $draft = DocumentDrafts::create($company, job: Jobs::create($company, People::create($company, null, '777100200')));

    $result = CompanyActions::run($company, new IssueDocumentContent($draft));

    expect($result->rejectionCode('none'))->toBe('buyer_name_missing')
        ->and(DocumentDrafts::load($company, $draft)->state)->toBe(Document::DRAFT)
        ->and(DocumentDrafts::count($company, 'number_series'))->toBe(0);
});

it('jméno odběratele je fakturační název; zákazník bez jména s fakturačním názvem se vystaví, bez názvu nese jméno člověka', function (?string $person, bool $business, string $name) {
    $company = Companies::create('Hájek');
    $draft = DocumentDrafts::create($company, job: Jobs::create($company, People::create($company, $person, '777100201')));
    GoldenDocuments::billedBuyer($company, $draft, $business);

    expect(DocumentDrafts::issue($company, $draft))->toBe(1)
        ->and(DocumentDrafts::load($company, $draft)->buyer_snapshot['name'] ?? null)->toBe($name);
})->with([
    'firma s fakturačním názvem, člověk bez jména' => [null, true, 'Stavby Lipová s.r.o.'],
    'firma s fakturačním názvem, člověk se jménem' => ['Jan Novák', true, 'Stavby Lipová s.r.o.'],
    'soukromá osoba bez fakturačního názvu' => ['Jan Novák', false, 'Jan Novák'],
]);

it('neplátce bez DIČ a sídlo bez ulice vystavení projdou; doplněné údaje vystaví číslo 1', function (string $assignment) {
    $company = Companies::create('Hájek');
    $draft = draftWithCompanyChange($company, $assignment);

    expect(DocumentDrafts::issue($company, $draft))->toBe(1);
})->with([
    'neplátce bez DIČ' => ['vat_payer = false, dic = null'],
    // Obec bez ulic: ulice na dokladu není.
    'sídlo bez ulice' => ['address_street = null'],
]);

it('vystavení, které chybějící údaj odmítl, po doplnění údaje projde s prvním číslem řady', function () {
    $company = Companies::create('Hájek');
    $draft = draftWithCompanyChange($company, 'ico = null');
    expect(CompanyActions::run($company, new IssueDocumentContent($draft))->rejectionCode('none'))->toBe('supplier_ico_missing');

    CompanyActions::run($company, new RunStatement("update companies set ico = '12345678' where id = ?", [$company->id]));

    expect(DocumentDrafts::issue($company, $draft))->toBe(1)
        ->and(DocumentDrafts::load($company, $draft)->supplier_snapshot['ico'] ?? null)->toBe('12345678');
});

it('doklad s přenesením daňové povinnosti (§ 92e) bez DIČ odběratele se nevystaví', function () {
    $company = Companies::create('Hájek');
    CompanyActions::run($company, new RunStatement('update companies set vat_payer = true where id = ?', [$company->id]));
    $draft = DocumentDrafts::create($company);

    $result = CompanyActions::run($company, new IssueDocumentContent($draft, vatMode: 'reverse_charge_92e'));

    expect($result->rejectionCode('none'))->toBe('buyer_vat_id_missing')
        ->and(DocumentDrafts::load($company, $draft)->state)->toBe(Document::DRAFT)
        ->and(DocumentDrafts::count($company, 'number_series'))->toBe(0);
});

it('doklad § 92e s DIČ ve fakturačních údajích zákazníka se vystaví a snímek odběratele je nese', function () {
    $company = Companies::create('Hájek');
    CompanyActions::run($company, new RunStatement("update companies set vat_payer = true, dic = 'CZ12345678' where id = ?", [$company->id]));
    $draft = DocumentDrafts::create($company);
    GoldenDocuments::billedBuyer($company, $draft);

    $result = CompanyActions::run($company, new IssueDocumentContent($draft, vatMode: 'reverse_charge_92e'));

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and(DocumentDrafts::load($company, $draft)->buyer_snapshot)->toMatchArray([
            'name' => 'Stavby Lipová s.r.o.', 'ico' => '08812349', 'dic' => 'CZ08812349',
            'address' => ['street' => 'Lipová', 'building_number' => '1522/53a', 'city' => 'Hradec Králové', 'postal_code' => '50002', 'country' => 'CZ'],
        ]);
});

it('DIČ odběratele pravidlo čte ze stran: s DIČ odběratele doklad § 92e projde, bez něj ne', function (?string $dic, array $missing) {
    $supplier = ['name' => 'Hájek', 'ico' => '12345678', 'dic' => 'CZ12345678', 'vat_payer' => true, 'address' => ['building_number' => '12', 'city' => 'Praha', 'postal_code' => '11000', 'country' => 'CZ']];
    $check = fn (array $lines) => RequiredDetails::check($supplier, ['name' => 'Jan Novák', 'dic' => $dic], $lines);
    $missingOf = function (Closure $run): array {
        try {
            $run();
        } catch (Rejection $rejection) {
            return $rejection->data['missing'];
        }

        return [];
    };

    expect($missingOf(fn () => $check([['vat_mode' => 'standard'], ['vat_mode' => 'reverse_charge_92e']])))->toBe($missing)
        ->and($missingOf(fn () => $check([['vat_mode' => 'standard']])))->toBe([]);
})->with([
    'odběratel s DIČ' => ['CZ87654321', []],
    'odběratel bez DIČ' => [null, ['buyer_vat_id_missing']],
    'odběratel s prázdným DIČ' => [' ', ['buyer_vat_id_missing']],
]);
