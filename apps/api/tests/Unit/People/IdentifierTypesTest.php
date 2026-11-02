<?php

use App\Domain\People\Identifiers\Email\EmailType;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Identifiers\Phone\PhoneType;

function identifierTypes(): IdentifierTypes
{
    return new IdentifierTypes([new PhoneType, new EmailType]);
}

it('telefon převede na E.164, číslo bez předvolby bere jako české', function (string $zapis, string $e164) {
    $identifier = identifierTypes()->identify('phone', $zapis);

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
]);

it('odmítne, co není platné telefonní číslo', function (string $zapis) {
    expect(fn () => identifierTypes()->identify('phone', $zapis))->toThrow(InvalidIdentifier::class, 'Neplatný identifikátor druhu phone.');
})->with(['', 'anonymous', '1234', '+420 123', '777 123 45', '+420 777 123 456 789', 'jan@novak.cz']);

it('e-mail převede na malá písmena bez okolních mezer', function (string $zapis, string $normalizovany) {
    expect(identifierTypes()->identify('email', $zapis)->value)->toBe($normalizovany);
})->with([
    ['jan@novak.cz', 'jan@novak.cz'],
    ['  Jan.Novak@Example.CZ ', 'jan.novak@example.cz'],
]);

it('odmítne, co není e-mailová adresa', function (string $zapis) {
    expect(fn () => identifierTypes()->identify('email', $zapis))->toThrow(InvalidIdentifier::class, 'Neplatný identifikátor druhu email.');
})->with(['', 'jan', 'jan@', '@novak.cz', 'jan novak@novak.cz', '+420777123456']);

it('chybová zpráva neopakuje hodnotu: je to osobní údaj', function () {
    expect(fn () => identifierTypes()->identify('phone', 'zavolej 777'))->toThrow(fn (InvalidIdentifier $e) => expect($e->getMessage())->not->toContain('777'));
});

it('neznámý druh odmítne a registr nepustí dva druhy se stejným jménem', function () {
    expect(fn () => identifierTypes()->identify('fax', '+420777123456'))->toThrow(InvalidIdentifier::class, 'Neznámý druh identifikátoru fax.')
        ->and(fn () => new IdentifierTypes([new PhoneType, new PhoneType]))->toThrow(LogicException::class, 'Druh identifikátoru phone je registrovaný dvakrát')
        ->and(identifierTypes()->names())->toBe(['phone', 'email']);
});
