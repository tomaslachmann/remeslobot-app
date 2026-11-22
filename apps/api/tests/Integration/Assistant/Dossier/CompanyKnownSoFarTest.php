<?php

use App\Domain\Events\CueSubject;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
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

    $ofA = Dossiers::of($a, CueSubject::COMPANY, $a->id)['who']['known_so_far'];
    $ofB = Dossiers::of($b, CueSubject::COMPANY, $b->id)['who']['known_so_far'];

    expect($ofA)->toBe(['company_details' => null, 'ico' => false, 'price_list_items' => 1, 'people' => 2])
        ->and($ofB)->toBe(['company_details' => null, 'ico' => false, 'price_list_items' => 0, 'people' => 0]);
});

it('firma s údaji potvrzenými z registru: Bára ví, odkud je má, a že zná IČO', function () {
    $company = Companies::create('Hájek podlahy');
    // Složka jen čte; jak se údaje do firmy dostaly (potvrzení z ARES), drží testy údajů firmy.
    DB::connection(Connections::OWNER)->table('companies')->where('id', $company->id)->update([
        'ico' => '27074358', 'details_source' => 'register', 'details_confirmed_at' => now(), 'trade' => 'podlahy', 'region' => 'Praha',
    ]);

    expect(Dossiers::of($company, CueSubject::COMPANY, $company->id)['who']['known_so_far'])
        ->toBe(['company_details' => 'register', 'ico' => true, 'price_list_items' => 0, 'people' => 0]);
});
