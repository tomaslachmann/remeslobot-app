<?php

use App\Domain\People\Identifiers\Email\EmailType;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Identifiers\Phone\PhoneType;
use Tests\Support\Contracts;
use Tests\Support\People\FixedPhoneRegion;

function identifierTypes(): IdentifierTypes
{
    return new IdentifierTypes([new PhoneType(new FixedPhoneRegion('CZ')), new EmailType]);
}

/*
 * Zápisy čísel jsou společné s telefonem (`packages/contracts/identifiers/phone.json`, #238): otisk kontaktu počítá telefon
 * a server ho porovnává, takže obě strany musí dojít ke stejnému E.164.
 */
it('telefon převede na E.164 podle regionu firmy, nebo ho odmítne, stejně jako mobil', function (string $written, string $region, ?string $e164) {
    $identify = fn () => new IdentifierTypes([new PhoneType(new FixedPhoneRegion($region))])->identify('phone', $written);

    if ($e164 === null) {
        expect($identify)->toThrow(InvalidIdentifier::class, 'Neplatný identifikátor druhu phone.');

        return;
    }
    expect([$identify()->type, $identify()->value])->toBe(['phone', $e164]);
})->with(fn () => array_map(
    fn (array $case) => [$case['written'], $case['region'], $case['e164']],
    json_decode(Contracts::read('identifiers/phone.json'), true, flags: JSON_THROW_ON_ERROR)['cases'],
));

it('e-mail převede na malá písmena bez okolních mezer', function (string $written, string $normalized) {
    expect(identifierTypes()->identify('email', $written)->value)->toBe($normalized);
})->with([
    ['jan@novak.cz', 'jan@novak.cz'],
    ['  Jan.Novak@Example.CZ ', 'jan.novak@example.cz'],
]);

it('odmítne, co není e-mailová adresa', function (string $written) {
    expect(fn () => identifierTypes()->identify('email', $written))->toThrow(InvalidIdentifier::class, 'Neplatný identifikátor druhu email.');
})->with(['', 'jan', 'jan@', '@novak.cz', 'jan novak@novak.cz', '+420777123456']);

it('chybová zpráva neopakuje hodnotu: je to osobní údaj', function () {
    $inputs = ['zavolej mi prosím na 777 123 456, jsem Jan Novák z Brna', '+420 123', 'jan.novak@'];

    foreach ($inputs as $input) {
        foreach (['phone', 'email'] as $kind) {
            try {
                identifierTypes()->identify($kind, $input);
            } catch (InvalidIdentifier $e) {
                expect([$e->getMessage(), $e->data])->toContainNoPersonalData([...$inputs, '777 123 456', 'Jan Novák']);
            }
        }
    }
});

it('neznámý druh odmítne a registr nepustí modul nesprávného typu ani dva druhy se stejným jménem', function () {
    expect(fn () => identifierTypes()->identify('fax', '+420777123456'))->toThrow(InvalidIdentifier::class, 'Neznámý druh identifikátoru fax.')
        ->and(fn () => new IdentifierTypes([new PhoneType(new FixedPhoneRegion('CZ')), new PhoneType(new FixedPhoneRegion('CZ'))]))->toThrow(LogicException::class, 'Druh identifikátoru phone je registrovaný dvakrát')
        ->and(fn () => new IdentifierTypes([new stdClass]))->toThrow(LogicException::class, 'neimplementuje')
        ->and(identifierTypes()->names())->toBe(['phone', 'email']);
});
