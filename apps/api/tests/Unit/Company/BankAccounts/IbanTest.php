<?php

use App\Domain\Company\BankAccounts\Iban;
use App\Domain\Company\BankAccounts\InvalidIban;

it('přijme platný český IBAN a tištěný zápis převede na elektronický tvar', function (string $input, string $expected) {
    expect(Iban::parse($input)->value)->toBe($expected);
})->with([
    'český účet' => ['CZ9106000000000000000123', 'CZ9106000000000000000123'],
    'český účet s předčíslím' => ['CZ6508000000192000145399', 'CZ6508000000192000145399'],
    'tištěný po čtveřicích' => ['CZ65 0800 0000 1920 0014 5399', 'CZ6508000000192000145399'],
    'malými písmeny' => ['cz6508000000192000145399', 'CZ6508000000192000145399'],
]);

it('odmítne hodnotu bez tvaru českého IBAN nebo s nesedící kontrolou modulo 97 a hodnotu v důvodu neopakuje', function (string $input) {
    try {
        Iban::parse($input);
        $this->fail('IBAN měl být odmítnutý.');
    } catch (InvalidIban $rejection) {
        expect($rejection->reasonCode)->toBe('invalid_iban')
            ->and($rejection->getMessage())->not->toContain(trim($input) === '' ? 'CZ' : $input)
            ->and($rejection->data)->toBe([]);
    }
})->with([
    'prázdný' => [''],
    'jen mezery' => ['   '],
    'změněná kontrolní číslice' => ['CZ9206000000000000000123'],
    'přehozené číslice účtu' => ['CZ6508000000192000145939'],
    'české číslo účtu místo IBAN' => ['19-2000145399/0800'],
    'bez kódu země' => ['6508000000192000145399'],
    'nepovolený znak' => ['CZ65-0800-0000-1920-0014-5399'],
    // Modulo 97 sedí, tvar CZ ne: dopočtené kontrolní číslice chybu v délce nebo znacích nepoznají.
    'CZ s 23 znaky a platným modulo 97' => ['CZ340800000019200014539'],
    'CZ s 25 znaky a platným modulo 97' => ['CZ09080000001920001453991'],
    'CZ s 35 znaky a platným modulo 97' => ['CZ090800000019200014539900000000000'],
    'CZ s písmenem v čísle a platným modulo 97' => ['CZ620800000019200014539A'],
    'slovenský IBAN (země mimo tabulku)' => ['SK3112000000198742637541'],
    'britský IBAN (země mimo tabulku)' => ['GB82WEST12345698765432'],
]);
