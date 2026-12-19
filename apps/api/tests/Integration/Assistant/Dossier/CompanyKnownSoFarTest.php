<?php

use App\Domain\Company\BankAccounts\BankAccount;
use App\Domain\Company\BankAccounts\CzechAccountNumber;
use App\Domain\Events\CueSubject;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\PriceList;

/*
 * První ráno (#76, návrh 30h): složka firmy říká, co Bára o firmě už ví (`who.known_so_far`), ať to neříká od oka.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | firma hned po založení | údaje firmy žádné, IČO ne, ceník 0, lidí 0 (drží `CompanyDossierTest`) |
 * | potvrzená a nepotvrzená položka ceníku, dva lidé | ceník 1 (jen potvrzené), lidí 2 |
 * | firma B | počty firmy A nevidí |
 * | firma s údaji potvrzenými z registru | `company_details: register`, `ico: true`; obor a region nese prompt jinde (`companyBrief`), tady nejsou |
 * | firma bez údaje o zápisu v rejstříku / s ním (#1473) | `registry_entry: false` / `true`; doptání je #1474 |
 * | firma s jedním nevýchozím účtem (#1557) | `bank_accounts: 1`, `default_bank_account: false`; firma B účet firmy A nevidí; čísla účtů tu nejsou |
 * | po změně plátcovství potvrzené položky bez sazby (plátce) nebo se sazbou (neplátce), oba směry (#525) | `price_list_vat_mismatch` je jejich počet; nepotvrzené a položky beze změny plátcovství se nepočítají |
 * | plátce s cenami bez DPH / s DPH, neplátce s kterýmkoli základem (#526) | `price_basis` `net` / `gross` / `null` |
 * | firma bez vybrané dvojice, pracovní doby a dohod (#1647) | `assistant_pair: false`, `working_hours: false`, `free_agreements: 0`, `template_agreements: false`; s údaji člena to drží `UntaughtKnowledgeTest` |
 */

uses(CleanDatabase::class);

it('počítá jen potvrzený ceník a lidi vlastní firmy', function () {
    $a = Companies::create('Hájek podlahy');
    $b = Companies::create('Novák střechy');
    PriceList::acceptSignatures();
    PriceList::confirmedItem($a, 'Pokládka vinylu');
    PriceList::item($a, 'Lišty');
    People::create($a, 'Jan Novák', '777123456');
    People::create($a, 'Eva Malá', '777123457');
    DB::connection(Connections::OWNER)->table('company_bank_accounts')->insert([
        'id' => (string) Str::uuid7(), 'company_id' => $a->id, ...BankAccount::columns(CzechAccountNumber::parse('123/0600')), 'is_default' => false, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $ofA = Dossiers::of($a, CueSubject::COMPANY, $a->id)['who']['known_so_far'];
    $ofB = Dossiers::of($b, CueSubject::COMPANY, $b->id)['who']['known_so_far'];

    expect($ofA)->toBe(['company_details' => null, 'ico' => false, 'price_list_items' => 1, 'people' => 2, 'registry_entry' => false, 'bank_accounts' => 1, 'default_bank_account' => false, 'price_list_vat_mismatch' => 0, 'price_basis' => null, 'assistant_pair' => false, 'working_hours' => false, 'free_agreements' => 0, 'template_agreements' => false])
        ->and($ofB)->toBe(['company_details' => null, 'ico' => false, 'price_list_items' => 0, 'people' => 0, 'registry_entry' => false, 'bank_accounts' => 0, 'default_bank_account' => false, 'price_list_vat_mismatch' => 0, 'price_basis' => null, 'assistant_pair' => false, 'working_hours' => false, 'free_agreements' => 0, 'template_agreements' => false]);
});

it('firma s údaji potvrzenými z registru: Bára ví, odkud je má, a že zná IČO', function () {
    $company = Companies::create('Hájek podlahy');
    // Složka jen čte; jak se údaje do firmy dostaly (potvrzení z ARES), drží testy údajů firmy.
    DB::connection(Connections::OWNER)->table('companies')->where('id', $company->id)->update([
        'ico' => '27074358', 'details_source' => 'register', 'details_confirmed_at' => now(), 'trade' => 'podlahy', 'region' => 'Praha',
        'registry_entry' => 'Zapsáno v obchodním rejstříku, spisová značka C 123456/MSPH.', 'registry_entry_source' => 'register',
    ]);

    expect(Dossiers::of($company, CueSubject::COMPANY, $company->id)['who']['known_so_far'])
        ->toBe(['company_details' => 'register', 'ico' => true, 'price_list_items' => 0, 'people' => 0, 'registry_entry' => true, 'bank_accounts' => 0, 'default_bank_account' => false, 'price_list_vat_mismatch' => 0, 'price_basis' => null, 'assistant_pair' => false, 'working_hours' => false, 'free_agreements' => 0, 'template_agreements' => false]);
});

it('po změně plátcovství počítá potvrzené položky, kterým nesedí sazba', function (bool $payerBefore, bool $payerAfter, int $mismatch) {
    $company = Companies::create('Hájek podlahy');
    PriceList::acceptSignatures();
    PriceList::vatPayer($company, $payerBefore);
    $vat = $payerBefore ? 'standard' : null;
    foreach (['Pokládka vinylu', 'Lišty'] as $name) {
        PriceList::confirm($company, CompanyActions::string(PriceList::add($company, $name, vatCode: $vat)->data['item_id'] ?? null, 'Položka nevznikla.'));
    }
    PriceList::add($company, 'Prahy', vatCode: $vat);
    PriceList::vatPayer($company, $payerAfter);

    expect(Dossiers::of($company, CueSubject::COMPANY, $company->id)['who']['known_so_far']['price_list_vat_mismatch'])->toBe($mismatch);
})->with([
    'neplátce zůstal neplátcem' => [false, false, 0],
    'neplátce se stal plátcem' => [false, true, 2],
    'plátce zůstal plátcem' => [true, true, 0],
    'plátce se stal neplátcem' => [true, false, 2],
]);

it('základ cen v ceníku zná u plátce, neplátce se netýká', function (bool $payer, string $basis, ?string $known) {
    $company = Companies::create('Hájek podlahy');
    PriceList::run($company, new RunStatement('update companies set vat_payer = ?, price_basis = ? where id = ?', [$payer ? 'true' : 'false', $basis, $company->id]));

    expect(Dossiers::of($company, CueSubject::COMPANY, $company->id)['who']['known_so_far']['price_basis'])->toBe($known);
})->with([
    'plátce bez DPH' => [true, 'net', 'net'],
    'plátce s DPH' => [true, 'gross', 'gross'],
    'neplátce' => [false, 'gross', null],
]);
