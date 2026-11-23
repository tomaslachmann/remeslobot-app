<?php

use App\Domain\Company\BankAccounts\CzechAccountNumber;
use App\Domain\Company\BankAccounts\InvalidAccountNumber;

it('z českého čísla účtu dopočítá IBAN, zápis převede na jeden tvar a dá číslo bez kódu banky', function (string $input, ?string $prefix, string $number, string $bankCode, string $iban, string $formatted, string $accountId) {
    $account = CzechAccountNumber::parse($input);

    expect([$account->prefix, $account->number, $account->bankCode, $account->iban->value, $account->formatted(), $account->accountId()])
        ->toBe([$prefix, $number, $bankCode, $iban, $formatted, $accountId]);
})->with([
    's předčíslím' => ['19-2000145399/0800', '19', '2000145399', '0800', 'CZ6508000000192000145399', '19-2000145399/0800', '19-2000145399'],
    'bez předčíslí' => ['2000145399/0800', null, '2000145399', '0800', 'CZ7908000000002000145399', '2000145399/0800', '2000145399'],
    'krátké číslo (IBAN z příkladu specifikace QR platby)' => ['123/0600', null, '123', '0600', 'CZ9106000000000000000123', '123/0600', '123'],
    'předčíslí s nulami zleva' => ['000019-2000145399/0800', '19', '2000145399', '0800', 'CZ6508000000192000145399', '19-2000145399/0800', '19-2000145399'],
    'předčíslí ze samých nul' => ['000000-123/0600', null, '123', '0600', 'CZ9106000000000000000123', '123/0600', '123'],
    'číslo s nulami zleva' => ['0000000123/0600', null, '123', '0600', 'CZ9106000000000000000123', '123/0600', '123'],
    's mezerami' => [' 19 - 2000145399 / 0800 ', '19', '2000145399', '0800', 'CZ6508000000192000145399', '19-2000145399/0800', '19-2000145399'],
]);

it('odmítne zápis bez tvaru čísla účtu nebo s nesedící kontrolou modulo 11 a hodnotu v důvodu neopakuje', function (string $input) {
    try {
        CzechAccountNumber::parse($input);
        $this->fail('Číslo účtu mělo být odmítnuté.');
    } catch (InvalidAccountNumber $rejection) {
        expect($rejection->reasonCode)->toBe('invalid_account_number')
            ->and($rejection->getMessage())->not->toContain('2000145')
            ->and($rejection->data)->toBe([]);
    }
})->with([
    'prázdné' => [''],
    'nesedí kontrola čísla' => ['2000145398/0800'],
    'nesedí kontrola předčíslí' => ['18-2000145399/0800'],
    'kód banky o třech číslicích' => ['2000145399/800'],
    'kód banky o pěti číslicích' => ['2000145399/08000'],
    'číslo o 11 číslicích' => ['20001453990/0800'],
    'předčíslí o 7 číslicích' => ['1000019-2000145399/0800'],
    'bez kódu banky' => ['2000145399'],
    'písmeno v čísle' => ['20001453A9/0800'],
    'samé nuly' => ['0000000000/0800'],
    'IBAN místo čísla účtu' => ['CZ6508000000192000145399'],
]);
