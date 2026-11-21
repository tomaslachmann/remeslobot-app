<?php

use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
use App\Domain\Rules\RuleTarget;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Log;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * Okno zahajovaných zpráv (`initiation_window`, #260 část a2): dohoda je jediná pravda o okně (orchestrátor
 * 21. 11. 2026, varianta A). Zapisuje ji akce řemeslníka `SetInitiationWindow`, okno firmy (`InitiationWindow`)
 * ji čte; bez dohody platí výchozí Po–Pá 8–18. Zahajovaná zpráva podle okna: MessageWindowTest.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | řemeslník nastaví okno (dny v libovolném pořadí) | dohoda firmy, týden seřazený, kanonická věta kódem, potvrdil řemeslník; okno firmy je její týden |
 * | stejné okno znovu, dny v jiném pořadí | nic nového, platí táž verze, stejný tvar výsledku |
 * | dohoda o okně přímo (`AgreeRule`) s jinou větou | větu složí kód z týdne, věta volajícího se nečte |
 * | celý týden, výslovně zakázaný den | věta jmenuje všech sedm dnů, zakázaný den „výslovně ne“ |
 * | bez dohody | dohoda neplatí, okno firmy je výchozí Po–Pá 8–18 |
 * | uložená dohoda bez týdne | čtení okna selže a zaloguje se, výchozí okno tiše nevrátí |
 * | okno bez úseků | věta „nikdy“, okno firmy zavřené |
 *
 * Zámek nastavení při změně okna (i přímou dohodou): OutboundSettingsLockTest.
 * | dohoda přímo bez týdne, s klíčem navíc, s neplatným úsekem | `invalid_rule_params`, nic |
 * | dohoda pro člověka | `scope_not_allowed` |
 */

/** @return array<int, list<array{string, string}>> */
function companyWindow(Company $company): array
{
    return CompanyContext::run($company->id, fn () => InitiationWindow::of($company)->toArray());
}

it('řemeslník nastaví okno: platí dohoda firmy s týdnem a větou z kódu', function () {
    $a = Companies::create('Hájek podlahy');
    $tradesman = Outbound::tradesman($a);

    $id = CompanyActions::string(Outbound::window($a, [5 => [['09:00', '12:00'], ['13:00', '18:00']], 1 => [['09:00', '18:00']]], $tradesman)->data['rule_version_id'] ?? null, 'Okno se nezapsalo.');

    expect(Rules::stored($a, $id))->toMatchArray([
        'kind' => 'initiation_window', 'scope_type' => 'company', 'scope_id' => $a->id, 'origin' => 'sentence', 'confirmed_by' => $tradesman->id,
        'canonical_sentence' => 'Zákazníkům sama piš jen po 09:00–18:00, pá 09:00–12:00 a 13:00–18:00; jindy ne.',
    ])
        ->and(json_decode(Rules::stored($a, $id)['params'], true))->toBe(['week' => [1 => [['09:00', '18:00']], 5 => [['09:00', '12:00'], ['13:00', '18:00']]]])
        ->and(companyWindow($a))->toBe([1 => [['09:00', '18:00']], 5 => [['09:00', '12:00'], ['13:00', '18:00']]]);
});

it('stejné okno s dny v jiném pořadí nic nezmění', function () {
    $a = Companies::create('Hájek podlahy');
    $first = Outbound::window($a, [1 => [['09:00', '18:00']], 5 => [['09:00', '12:00']]]);

    $again = Outbound::window($a, [5 => [['09:00', '12:00']], 1 => [['09:00', '18:00']]]);

    expect($again->data)->toBe($first->data)
        ->and(array_keys($again->data))->toBe(['rule_id', 'rule_version_id'])
        ->and(Rules::count($a))->toBe(1);
});

it('dohoda o okně přímo dostane větu z kódu, ne od volajícího', function () {
    $a = Companies::create('Hájek podlahy');

    $id = Rules::id(Rules::agree($a, 'initiation_window', 'company', null, 'Piš zprávy do 9.', ['week' => [1 => [['09:00', '18:00']]]]));

    expect(Rules::stored($a, $id)['canonical_sentence'])->toBe('Zákazníkům sama piš jen po 09:00–18:00; jindy ne.');
});

it('věta jmenuje všech sedm dnů a výslovně zakázaný den odliší od nenastaveného', function () {
    $a = Companies::create('Hájek podlahy');
    $week = [1 => [['08:00', '18:00']], 2 => [['08:00', '17:00']], 3 => [['09:00', '18:00']], 4 => [['07:00', '15:00']], 5 => [['08:00', '12:00']], 6 => [['09:00', '11:00']], 7 => [['10:00', '11:00']]];

    $all = CompanyActions::string(Outbound::window($a, $week)->data['rule_version_id'] ?? null, 'Okno se nezapsalo.');
    $forbidden = CompanyActions::string(Outbound::window($a, [1 => [['08:00', '18:00']], 6 => [], 7 => []])->data['rule_version_id'] ?? null, 'Okno se nezapsalo.');

    expect(Rules::stored($a, $all)['canonical_sentence'])->toBe('Zákazníkům sama piš jen po 08:00–18:00, út 08:00–17:00, st 09:00–18:00, čt 07:00–15:00, pá 08:00–12:00, so 09:00–11:00, ne 10:00–11:00; jindy ne.')
        ->and(Rules::stored($a, $forbidden)['canonical_sentence'])->toBe('Zákazníkům sama piš jen po 08:00–18:00; so a ne výslovně ne; jindy ne.');
});

it('bez dohody platí výchozí okno Po–Pá 8–18', function () {
    $a = Companies::create('Hájek podlahy');

    expect(Rules::inEffect($a, 'initiation_window', new RuleTarget))->toBeNull()
        ->and(companyWindow($a))->toBe(array_fill_keys([1, 2, 3, 4, 5], [['08:00', '18:00']]));
});

it('uložená dohoda bez týdne shodí čtení okna a zaloguje se, výchozí okno nevrátí', function () {
    $a = Companies::create('Hájek podlahy');
    Rules::run($a, new InsertRow('rule_versions', Rules::row($a, Rules::identity($a), 'initiation_window', 'Zákazníkům sama piš jen po 09:00–18:00; jindy ne.', '[2026-01-01 00:00:00+00,)')));
    Log::spy();

    expect(fn () => companyWindow($a))->toThrow(UnexpectedValueException::class);
    Log::shouldHaveReceived('error')->once();
});

it('okno bez úseků: Bára sama nepíše nikdy', function () {
    $a = Companies::create('Hájek podlahy');

    $id = CompanyActions::string(Outbound::window($a, [])->data['rule_version_id'] ?? null, 'Okno se nezapsalo.');

    expect(Rules::stored($a, $id)['canonical_sentence'])->toBe('Zákazníkům sama nepiš nikdy.')
        ->and(companyWindow($a))->toBe([]);
});

it('dohoda o okně potřebuje platný týden', function (array $params) {
    $a = Companies::create('Hájek podlahy');

    expect(Rules::agree($a, 'initiation_window', 'company', null, 'Piš zprávy do 9.', $params)->data['code'] ?? null)->toBe('invalid_rule_params')
        ->and(Rules::count($a))->toBe(0);
})->with([
    'bez týdne' => [[]],
    'klíč navíc' => [['week' => [], 'holidays' => true]],
    'úsek obráceně' => [['week' => [1 => [['18:00', '09:00']]]]],
    'týden není seznam dnů' => [['week' => 'po–pá']],
]);

it('okno platí jen pro celou firmu', function () {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');

    expect(Rules::agree($a, 'initiation_window', 'person', $novak, 'Novákovi piš do 9.', ['week' => []])->data['code'] ?? null)->toBe('scope_not_allowed');
});
