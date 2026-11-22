<?php

use App\Domain\Company\Company;
use App\Domain\Rules\Kinds\NeverInitiate\NeverInitiateRules;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * Dohoda „nikdy nezahajuj“ s oblastí (`never_initiate`, #260 část b1): volitelná oblast (`appointments`, `money`,
 * `messages`) omezí dohodu na zprávy té oblasti. O zahajované zprávě rozhodne nejkonkrétnější dohoda, která se na ni
 * vztahuje (bez oblasti, nebo s oblastí zprávy); neutrální zpráva oblast nemá. Vynucení na hranici a v myšlení:
 * NeverInitiateTest.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | dohoda s oblastí, bez oblasti, `area: null` | uloží se s oblastí, bez ní, bez ní |
 * | neznámá oblast, klíč navíc, `forbids` není ano/ne | `invalid_rule_params`, nic |
 * | člověk: jen oblast zpráv | zakáže zprávu ze zpráv; termín a neutrální zprávu ne |
 * | firma „nikdy nezahajuj“ a člověk „o zprávách piš“ | zprávy ze zpráv projdou, termín a neutrální zpráva ne |
 * | firma „nikdy nezahajuj“ a člověk „piš“ | nic nezakazuje (konkrétnější vyhrává) |
 * | jiný člověk | dohoda člověka ho nedrží |
 */

/** Dohoda „nikdy nezahajuj“, která zprávu oblasti `$area` pro zákazníka `$person` zakazuje, jako její věta, nebo `null`. */
function forbiddingSentence(Company $company, string $person, ?string $area): ?string
{
    return CompanyContext::run($company->id, fn () => app(NeverInitiateRules::class)->forbidding(Rules::customer($person), $area)?->sentence);
}

it('dohoda s oblastí i bez ní se uloží; oblast null je dohoda bez oblasti', function (array $params, array $stored) {
    $a = Companies::create('Hájek podlahy');

    $id = Rules::id(Rules::agree($a, 'never_initiate', 'company', null, 'Zákazníkům sama nepiš.', $params));

    expect(json_decode(Rules::stored($a, $id)['params'], true))->toEqual($stored);
})->with([
    'oblast zpráv' => [['forbids' => true, 'area' => 'messages'], ['forbids' => true, 'area' => 'messages']],
    'oblast peněz' => [['area' => 'money', 'forbids' => false], ['forbids' => false, 'area' => 'money']],
    'bez oblasti' => [['forbids' => true], ['forbids' => true]],
    'oblast null' => [['forbids' => true, 'area' => null], ['forbids' => true]],
]);

it('neplatné parametry odmítne a nic nezapíše', function (array $params) {
    $a = Companies::create('Hájek podlahy');

    $result = Rules::agree($a, 'never_initiate', 'company', null, 'Zákazníkům sama nepiš.', $params);

    expect($result->ok())->toBeFalse()
        ->and($result->data['code'] ?? null)->toBe('invalid_rule_params')
        ->and(Rules::inEffect($a, 'never_initiate', Rules::customer((string) Str::uuid7())))->toBeNull();
})->with([
    'neznámá oblast' => [['forbids' => true, 'area' => 'reviews']],
    'oblast není text' => [['forbids' => true, 'area' => ['messages']]],
    'klíč navíc' => [['forbids' => true, 'area' => 'messages', 'channel' => 'sms']],
    'forbids není ano/ne' => [['forbids' => 'yes', 'area' => 'messages']],
    'bez forbids' => [['area' => 'messages']],
]);

it('dohoda člověka jen pro oblast zpráv zakáže jen zprávu ze zpráv', function () {
    $a = Companies::create('Hájek podlahy');
    $father = People::create($a, 'Josef Tchán', '777123456');
    Rules::agree($a, 'never_initiate', 'person', $father, 'Tchánovi nikdy nepřipomínej.', ['forbids' => true, 'area' => 'messages']);

    expect(forbiddingSentence($a, $father, 'messages'))->toBe('Tchánovi nikdy nepřipomínej.')
        ->and(forbiddingSentence($a, $father, 'appointments'))->toBeNull()
        ->and(forbiddingSentence($a, $father, null))->toBeNull()
        ->and(forbiddingSentence($a, (string) Str::uuid7(), 'messages'))->toBeNull();
});

it('konkrétnější dohoda jiné oblasti obecnější zákaz nezruší', function () {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');
    Rules::agree($a, 'never_initiate', 'company', null, 'Zákazníkům sama nikdy nepiš.', ['forbids' => true]);
    Rules::agree($a, 'never_initiate', 'person', $novak, 'Novákovi upomínky klidně posílej.', ['forbids' => false, 'area' => 'messages']);

    expect(forbiddingSentence($a, $novak, 'messages'))->toBeNull()
        ->and(forbiddingSentence($a, $novak, 'appointments'))->toBe('Zákazníkům sama nikdy nepiš.')
        ->and(forbiddingSentence($a, $novak, null))->toBe('Zákazníkům sama nikdy nepiš.');
});

it('konkrétnější dohoda bez oblasti zákaz firmy zruší pro každou oblast („Novákovi piš“)', function (?string $area) {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');
    Rules::agree($a, 'never_initiate', 'company', null, 'Zákazníkům sama nikdy nepiš.', ['forbids' => true]);
    Rules::agree($a, 'never_initiate', 'person', $novak, 'Novákovi piš.', ['forbids' => false]);

    expect(forbiddingSentence($a, $novak, $area))->toBeNull()
        ->and(forbiddingSentence($a, (string) Str::uuid7(), $area))->toBe('Zákazníkům sama nikdy nepiš.');
})->with(['zprávy' => 'messages', 'termíny' => 'appointments', 'neutrální' => null]);
