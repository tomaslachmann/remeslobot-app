<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\SearchBusinessRegister\SearchBusinessRegisterTool;
use App\Domain\BusinessRegister\RegisteredBusiness;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\Businesses;
use Tests\Support\CleanDatabase;

/*
 * Dohledání firmy v registru firem nástrojem Báry `search_business_register` (#48 krok 4b) přes šev tahu
 * s fake modelem a fake registrem: podle IČO, nebo podle jména; co dál, říká výsledek podle toho, jak hledání
 * dopadlo. Co je IČO a co jméno, rozhodne model; kód IČO jen ověří kontrolní číslicí.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

/** Řemeslník chce fakturu na firmu a Bára zavolá `search_business_register` s `$input`. */
function registerSearch(Appointments $scene, array $input): FakeModel
{
    return TradesmanTurns::ask($scene, 'Novák chce fakturu na firmu.', [Reply::withToolCall(SearchBusinessRegisterTool::NAME, $input, id: 'call_register'), Reply::withText('Našla jsem ji.')]);
}

/** @return array{0: mixed, 1: bool} tělo výsledku pro model (nebo text chyby) a jestli je chybou */
function registerResult(FakeModel $model): array
{
    [$text, $error] = ReplyTurns::results($model)[0];
    $text = explode("\n\nV tomto tahu", $text)[0];

    return [$error ? $text : json_decode($text, true, flags: JSON_THROW_ON_ERROR), $error];
}

it('podle IČO (i s mezerami) vrátí název, sídlo, DIČ a plátcovství se zdrojem', function () {
    Businesses::fake()->add(Businesses::prague());

    [$result, $error] = registerResult(registerSearch($this->scene, ['ico' => '088 12 349']));

    expect($error)->toBeFalse()
        ->and($result['source'])->toBe(SearchBusinessRegisterTool::NAME)
        ->and($result['body']['status'])->toBe('found')
        ->and($result['body']['businesses'])->toBe([[
            'ico' => Businesses::PRAGUE, 'name' => 'Jan Zkušební', 'dic' => 'CZ7801011234', 'vat_payer' => true,
            'address' => ['street' => 'Zkušební', 'building_number' => '1522/53a', 'city' => 'Praha 6', 'postal_code' => '16200', 'country' => 'CZ'],
            'legal_form' => 'Fyzická osoba podnikající dle živnostenského zákona', 'registry_entry' => null,
        ]])
        ->and($result['body'])->not->toHaveKey('total')
        ->and($result['body']['hint'])->toContain('propose_billing_details');
});

it('zaniklá firma nese datum zániku a rada říká, že se nenavrhuje', function () {
    $prague = Businesses::prague();
    Businesses::fake()->add(new RegisteredBusiness($prague->ico, $prague->name, $prague->dic, false, $prague->address, $prague->legalForm, $prague->establishedOn, '2024-06-30', $prague->legalFormName));

    [$result] = registerResult(registerSearch($this->scene, ['ico' => Businesses::PRAGUE]));

    expect($result['body']['businesses'][0]['ceased_on'])->toBe('2024-06-30')
        ->and($result['body']['hint'])->toContain('Firmu s ceased_on nenavrhuj: zanikla, řekni to řemeslníkovi.');
});

it('podle jména pošle dotaz registru beze změny a vrátí nejvýš pět shod s počtem všech', function () {
    $register = Businesses::fake();
    $register->answer('Zkušební', ...array_fill(0, 7, Businesses::lhota()));

    [$result] = registerResult(registerSearch($this->scene, ['name' => 'Zkušební']));

    expect($register->queries())->toBe(['Zkušební'])
        ->and($result['body']['businesses'])->toHaveCount(5)
        ->and($result['body']['total'])->toBe(7);
});

it('co hledání nenašlo nebo registr neodpověděl, je výsledek s radou, ne chyba', function (Closure $arrange, array $input, string $status, string $hint) {
    $arrange(Businesses::fake());

    [$result, $error] = registerResult(registerSearch($this->scene, $input));

    expect($error)->toBeFalse()
        ->and($result['body'])->toMatchArray(['status' => $status, 'businesses' => []])
        ->and($result['body']['hint'])->toContain($hint);
})->with([
    'IČO registr nezná' => [fn () => null, ['ico' => Businesses::LHOTA], 'not_found', 'Zeptej se řemeslníka na IČO'],
    'jménu odpovídá moc firem' => [fn ($register) => $register->tooMany('Novák'), ['name' => 'Novák'], 'too_many', 'přesnější název'],
    'registr neodpovídá' => [fn ($register) => $register->unavailable(), ['ico' => Businesses::PRAGUE], 'unavailable', 'sám'],
]);

it('neplatné IČO, obojí nebo nic je chyba pro model a do registru nic nejde', function (array $input, string $error) {
    $register = Businesses::fake();
    $register->onLookup(fn () => throw new LogicException('Registr se nemá ptát.'));

    expect(registerResult(registerSearch($this->scene, $input)))->toBe([$error, true])
        ->and($register->queries())->toBe([]);
})->with([
    'špatná kontrolní číslice' => [['ico' => '08812348'], 'Tohle IČO nemá platný tvar (osm číslic, poslední kontrolní). Ověř si ho u řemeslníka, nehledej jiné.'],
    'IČO i jméno' => [['ico' => Businesses::PRAGUE, 'name' => 'Zkušební'], 'Pošli buď ico, nebo name, ne obojí ani nic.'],
    'nic' => [['name' => '  '], 'Pošli buď ico, nebo name, ne obojí ani nic.'],
]);
