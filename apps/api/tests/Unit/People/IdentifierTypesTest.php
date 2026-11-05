<?php

use App\Domain\People\Identifiers\Email\EmailType;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Identifiers\Phone\PhoneType;
use Tests\Support\People\FixedPhoneRegion;

function identifierTypes(): IdentifierTypes
{
    return new IdentifierTypes([new PhoneType(new FixedPhoneRegion('CZ')), new EmailType]);
}

it('telefon převede na E.164, číslo bez předvolby bere jako české', function (string $written, string $e164) {
    $identifier = identifierTypes()->identify('phone', $written);

    expect([$identifier->type, $identifier->value])->toBe(['phone', $e164]);
})->with([
    ['+420777123456', '+420777123456'],
    ['+420 777 123 456', '+420777123456'],
    ['777 123 456', '+420777123456'],
    ['777-123-456', '+420777123456'],
    ['00420 777 123 456', '+420777123456'],
    ['(+420) 777 123 456', '+420777123456'],
    ['+421 905 123 456', '+421905123456'],
    ['+49 30 1234567', '+49301234567'],
    ['tel:+420777123456', '+420777123456'],
    ['777/123/456', '+420777123456'],
    'nezlomitelné mezery' => ["+420\u{00A0}777\u{00A0}123\u{00A0}456", '+420777123456'],
    'úzká nezlomitelná mezera' => ["777\u{202F}123\u{202F}456", '+420777123456'],
]);

it('odmítne, co není platné telefonní číslo', function (string $written) {
    expect(fn () => identifierTypes()->identify('phone', $written))->toThrow(InvalidIdentifier::class, 'Neplatný identifikátor druhu phone.');
})->with(['', 'anonymous', '1234', '+420 123', '777 123 45', '+420 777 123 456 789', 'jan@novak.cz', 'zavolej 777123456', '777-CALL-ME', '777 123 456 ext. 12', '+420 777 123 456 #12', 'tel:']);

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
