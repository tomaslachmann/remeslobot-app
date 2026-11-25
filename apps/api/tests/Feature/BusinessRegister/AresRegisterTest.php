<?php

use App\Domain\BusinessRegister\Drivers\Ares\AresRegister;
use App\Domain\BusinessRegister\EconomicActivity;
use App\Domain\BusinessRegister\Ico;
use App\Domain\BusinessRegister\LookupStatus;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/*
 * Adaptér ARES proti Http::fake s vymyšlenými odpověďmi ve tvaru REST API v3 (tests/Fixtures/Ares).
 */

const ARES = 'https://ares.gov.cz/ekonomicke-subjekty-v-be/rest/';

function aresFixture(string $name): mixed
{
    return json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/Ares/'.$name), true);
}

it('podle IČO převezme jméno, DIČ, plátcovství a sídlo po částech', function () {
    Http::fake([ARES.'ekonomicke-subjekty/08812349' => Http::response(aresFixture('subject-prague.json'))]);

    $lookup = app(AresRegister::class)->findByIco(Ico::parse('08812349'));

    expect($lookup->status)->toBe(LookupStatus::Found)->and($lookup->total)->toBe(1);
    $business = $lookup->matches[0];
    expect([$business->ico->value, $business->name, $business->dic, $business->vatPayer, $business->legalForm?->value, $business->establishedOn, $business->ceasedOn])
        ->toBe(['08812349', 'Jan Zkušební', 'CZ7801011234', true, '101', '2014-03-01', null])
        ->and($business->legalFormName)->toBe('Fyzická osoba podnikající dle živnostenského zákona')
        ->and($business->economicActivities)->toEqual([new EconomicActivity('43330', 'Obkládání stěn a pokládání podlahových krytin')])
        ->and((array) $business->address)->toBe([
            'street' => 'Zkušební', 'buildingNumber' => '1522/53a', 'city' => 'Praha 6', 'postalCode' => '16200', 'country' => 'CZ',
        ]);
});

it('hledá jménem s dotazem beze změny a limitem, přeskočí subjekt bez IČO', function () {
    Http::fake([ARES.'ekonomicke-subjekty/vyhledat' => Http::response(aresFixture('search.json'))]);

    $lookup = app(AresRegister::class)->searchByName('  Petr Zkušební, podlahy  ', 5);

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->data() === ['obchodniJmeno' => '  Petr Zkušební, podlahy  ', 'start' => 0, 'pocet' => 5]);
    expect($lookup->status)->toBe(LookupStatus::Found)
        ->and($lookup->total)->toBe(3)
        ->and(array_map(fn ($business) => $business->ico->value, $lookup->matches))->toBe(['11111119', '22222227']);
    [$village, $brno] = $lookup->matches;
    expect([$village->vatPayer, $village->dic, $village->ceasedOn])->toBe([false, 'CZ6501011234', '2020-12-31'])
        ->and((array) $village->address)->toBe(['street' => 'Lhota', 'buildingNumber' => '56', 'city' => 'Lhota', 'postalCode' => '79852', 'country' => 'CZ'])
        ->and([$brno->vatPayer, $brno->address?->street, $brno->address?->buildingNumber, $brno->address?->city])->toBe([true, 'Zkušební', '12', 'Brno']);
});

it('víc výsledků, než ARES vrátí, je too_many; prázdný seznam not_found', function () {
    Http::fakeSequence(ARES.'ekonomicke-subjekty/vyhledat')
        ->push(['kod' => 'CHYBA_VSTUPU', 'popis' => 'Zadaný dotaz vrací příliš mnoho výsledků.', 'subKod' => 'VYSTUP_PRILIS_MNOHO_VYSLEDKU'], 400)
        ->push(['pocetCelkem' => 0, 'ekonomickeSubjekty' => []]);
    $ares = app(AresRegister::class);

    expect($ares->searchByName('Novák', 10)->status)->toBe(LookupStatus::TooMany)
        ->and($ares->searchByName('Hájek podlahy Praha', 10)->status)->toBe(LookupStatus::NotFound);
});

it('jiné 400 od ARES je unavailable s varováním v logu, ne tiché not_found', function () {
    Log::spy();
    Http::fake([ARES.'*' => Http::response(['kod' => 'CHYBA_VSTUPU', 'subKod' => 'VSTUP_NEVALIDNI_FORMAT_ATRIBUTU'], 400)]);

    expect(app(AresRegister::class)->searchByName('???', 10)->status)->toBe(LookupStatus::Unavailable);
    Log::shouldHaveReceived('warning')->once()->with('ARES vrátil nečekanou odpověď.', ['status' => 400, 'code' => 'VSTUP_NEVALIDNI_FORMAT_ATRIBUTU']);
});

it('člen skupiny DPH je plátce s DIČ skupiny', function () {
    $subject = aresFixture('subject-prague.json');
    $subject['seznamRegistraci']['stavZdrojeDph'] = 'NEEXISTUJICI';
    $subject['seznamRegistraci']['stavZdrojeSkDph'] = 'AKTIVNI';
    $subject['dicSkDph'] = 'CZ699000001';
    Http::fake([ARES.'*' => Http::response($subject)]);

    $business = app(AresRegister::class)->findByIco(Ico::parse('08812349'))->single();

    expect([$business->vatPayer, $business->dic])->toBe([true, 'CZ699000001']);
});

it('člen skupiny DPH bez DIČ skupiny nedostane vlastní DIČ (převzetí pak odmítne akce)', function () {
    $subject = aresFixture('subject-prague.json');
    $subject['seznamRegistraci']['stavZdrojeSkDph'] = 'AKTIVNI';
    Http::fake([ARES.'*' => Http::response($subject)]);

    $business = app(AresRegister::class)->findByIco(Ico::parse('08812349'))->single();

    expect([$business->vatPayer, $business->dic])->toBe([true, null]);
});

it('IČO, které ARES nevede, je not_found', function () {
    Http::fake([ARES.'*' => Http::response(['kod' => 'NENALEZENO', 'subKod' => 'VYSTUP_SUBJEKT_NENALEZEN'], 404)]);

    expect(app(AresRegister::class)->findByIco(Ico::parse('27082440'))->status)->toBe(LookupStatus::NotFound);
});

it('timeout, chyba serveru i nečekaná odpověď skončí jako unavailable, ne výjimkou', function (Closure $response) {
    Log::spy();
    Http::fake([ARES.'*' => $response]);
    $ares = app(AresRegister::class);

    expect($ares->findByIco(Ico::parse('27082440'))->status)->toBe(LookupStatus::Unavailable)
        ->and($ares->searchByName('Jan Zkušební', 10)->status)->toBe(LookupStatus::Unavailable);
    // Do logu jde jen stav, ne dotaz (u OSVČ osobní údaj).
    Log::shouldNotHaveReceived('warning', fn (string $message, array $context = []) => str_contains(json_encode([$message, $context]) ?: '', 'Zku'));
})->with([
    'timeout' => fn () => fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
    '500' => fn () => fn () => Http::response(['kod' => 'OBECNA_CHYBA'], 500),
    '503 bez těla' => fn () => fn () => Http::response('', 503),
    'HTML místo JSON' => fn () => fn () => Http::response('<html>údržba</html>', 200),
    '404 jiné cesty' => fn () => fn () => Http::response(['status' => 404, 'error' => 'Not Found'], 404),
]);

it('volá ARES s timeouty z konfigurace', function () {
    config(['business_register.ares.timeout' => 2, 'business_register.ares.connect_timeout' => 1]);
    Http::fake([ARES.'*' => Http::response(aresFixture('subject-prague.json'))]);

    app(AresRegister::class)->findByIco(Ico::parse('08812349'));

    Http::assertSent(fn (Request $request) => $request->url() === ARES.'ekonomicke-subjekty/08812349' && $request->hasHeader('Accept', 'application/json'));
    Http::assertSentCount(1);
});

it('u neznámých kódů zachová kód a nevymýšlí název; chybějící činnosti jsou neznámé', function () {
    $subject = aresFixture('subject-prague.json');
    $subject['pravniForma'] = '999';
    $subject['czNace'] = ['43330', '99999', '43330'];
    $withoutActivities = $subject;
    unset($withoutActivities['czNace']);
    Http::fakeSequence(ARES.'*')->push($subject)->push($withoutActivities);
    $business = app(AresRegister::class)->findByIco(Ico::parse('08812349'))->single();
    expect($business->legalForm?->value)->toBe('999')->and($business->legalFormName)->toBeNull()
        ->and($business->economicActivities)->toEqual([
            new EconomicActivity('43330', 'Obkládání stěn a pokládání podlahových krytin'),
            new EconomicActivity('99999', null),
        ]);
    expect(app(AresRegister::class)->findByIco(Ico::parse('08812349'))->single()->economicActivities)->toBeNull();
});

it('rozlišuje prázdný seznam činností od chybného tvaru a ignoruje neplatné položky', function (mixed $codes, ?array $expected) {
    $subject = aresFixture('subject-prague.json');
    $subject['czNace'] = $codes;
    Http::fake([ARES.'*' => Http::response($subject)]);

    expect(app(AresRegister::class)->findByIco(Ico::parse('08812349'))->single()->economicActivities)->toEqual($expected);
})->with([
    'prázdný seznam' => [[], []],
    'objekt místo seznamu' => [['code' => '43330'], null],
    'neplatné položky' => [['', 7, '43330'], [new EconomicActivity('43330', 'Obkládání stěn a pokládání podlahových krytin')]],
]);

it('neplatný tvar právní formy z ARES nezabrání převzetí ostatních údajů', function (mixed $code) {
    $subject = aresFixture('subject-prague.json');
    $subject['pravniForma'] = $code;
    Http::fake([ARES.'*' => Http::response($subject)]);

    $business = app(AresRegister::class)->findByIco(Ico::parse('08812349'))->single();
    expect($business->name)->toBe('Jan Zkušební')
        ->and($business->legalForm)->toBeNull()
        ->and($business->legalFormName)->toBeNull();
})->with(['krátký' => ['10'], 'dlouhý' => ['1234'], 'písmena' => ['1A1'], 'koncový řádek' => ["101\n"], 'číslo' => [101]]);

/*
 * Zápis v rejstříku (#1473): spisová značka z `dalsiUdaje` se zdrojem `vr`, jak ji ARES dává, a příznak zápisu jen
 * v živnostenském rejstříku ze `seznamRegistraci`. Úřad u OSVČ se nedohledává (#487).
 */
it('převezme spisovou značku ze zdroje vr a příznak zápisu jen v živnostenském rejstříku', function (array $changes, ?string $fileNumber, bool $tradeOnly) {
    $subject = array_replace_recursive(aresFixture('subject-prague.json'), $changes);
    Http::fake([ARES.'*' => Http::response($subject)]);

    $business = app(AresRegister::class)->findByIco(Ico::parse('08812349'))->single();

    expect([$business->fileNumber, $business->inTradeRegisterOnly])->toBe([$fileNumber, $tradeOnly]);
})->with([
    'OSVČ jen v RŽP' => [[], null, true],
    'firma ve veřejném rejstříku i v RŽP' => [[
        'seznamRegistraci' => ['stavZdrojeVr' => 'AKTIVNI'],
        'dalsiUdaje' => [['datovyZdroj' => 'res'], ['datovyZdroj' => 'vr', 'spisovaZnacka' => 'C 123456/MSPH']],
    ], 'C 123456/MSPH', false],
    'stará značka bez aktivního veřejného rejstříku se nebere' => [[
        'seznamRegistraci' => ['stavZdrojeVr' => 'ZANIKLY'],
        'dalsiUdaje' => [['datovyZdroj' => 'vr', 'spisovaZnacka' => 'C 123456/MSPH']],
    ], null, true],
    'značka jiného zdroje se nebere' => [['dalsiUdaje' => [['datovyZdroj' => 'ros', 'spisovaZnacka' => 'X 1/ABC']]], null, true],
    'bez RŽP a bez značky' => [['seznamRegistraci' => ['stavZdrojeRzp' => 'ZANIKLY']], null, false],
    'chybný tvar dalsiUdaje' => [['dalsiUdaje' => 'vr'], null, true],
]);
