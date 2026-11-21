<?php

use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
use App\Domain\Rules\RuleTarget;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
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
 * | stejné okno znovu, dny v jiném pořadí | nic nového, platí táž verze |
 * | změna okna | výhradní zámek nastavení odchozích zpráv dřív, než akce čte platné okno |
 * | bez dohody | dohoda neplatí, okno firmy je výchozí Po–Pá 8–18 |
 * | okno bez úseků | věta „nikdy“, okno firmy zavřené |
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

    expect($again->data['rule_version_id'] ?? null)->toBe($first->data['rule_version_id'] ?? 'chybí')
        ->and(Rules::count($a))->toBe(1);
});

it('změna okna bere výhradní zámek nastavení dřív, než čte platné okno', function () {
    $a = Companies::create('Hájek podlahy');
    $lock = TransactionLock::key('outbound_settings', $a->id);
    $steps = [];
    DB::listen(function (QueryExecuted $query) use (&$steps, $lock) {
        $step = match (true) {
            str_contains($query->sql, 'pg_advisory_xact_lock(') && $query->bindings === [$lock] => 'lock',
            str_contains($query->sql, 'from rule_versions') => 'in_effect',
            default => null,
        };
        if ($step !== null && ! in_array($step, $steps, true)) {
            $steps[] = $step;
        }
    });

    Outbound::window($a, [1 => [['09:00', '18:00']]]);

    expect($steps)->toBe(['lock', 'in_effect']);
});

it('bez dohody platí výchozí okno Po–Pá 8–18', function () {
    $a = Companies::create('Hájek podlahy');

    expect(Rules::inEffect($a, 'initiation_window', new RuleTarget))->toBeNull()
        ->and(companyWindow($a))->toBe(array_fill_keys([1, 2, 3, 4, 5], [['08:00', '18:00']]));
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
