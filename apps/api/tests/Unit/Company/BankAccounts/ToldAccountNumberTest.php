<?php

use App\Domain\Actions\Rejection;
use App\Domain\Company\BankAccounts\InvalidAccountNumber;
use App\Domain\Company\BankAccounts\InvalidIban;
use App\Domain\Company\BankAccounts\ToldAccountNumber;

/*
 * Účet řečený řemeslníkem (#1557, review #1654): české číslo nebo český IBAN, z obojího týž účet; IBAN jiné země
 * je odmítnutí s důvodem `foreign_account`.
 */

it('české číslo i český IBAN dají týž účet', function (string $told, string $number) {
    $account = ToldAccountNumber::parse($told);

    expect([$account->formatted(), $account->iban->value])->toBe([$number, ToldAccountNumber::parse($number)->iban->value]);
})->with([
    'číslo' => ['2000145399/0800', '2000145399/0800'],
    'IBAN po čtveřicích' => ['CZ79 0800 0000 0020 0014 5399', '2000145399/0800'],
    'IBAN s předčíslím, malá písmena' => ['cz6508000000192000145399', '19-2000145399/0800'],
]);

it('neplatný český IBAN, IBAN s chybným číslem účtu a cizí IBAN odmítne s důvodem', function (string $told, string $code) {
    expect(fn () => ToldAccountNumber::parse($told))->toThrow(fn (Rejection $rejection) => expect($rejection->reasonCode)->toBe($code));
})->with([
    'nesedí kontrolní číslice' => ['CZ00 0800 0000 0020 0014 5399', InvalidIban::CODE],
    'cizí IBAN' => ['DE89 3704 0044 0532 0130 00', ToldAccountNumber::FOREIGN],
    'neplatné číslo' => ['2000145398/0800', InvalidAccountNumber::CODE],
]);
