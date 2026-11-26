<?php

use App\Domain\Company\BankAccounts\AccountNumberMentions;

/*
 * Pojistka paměti a dohod (#1557, review #1654 S3): za číslo účtu se bere jen číslo s předčíslím nebo s aspoň šesti
 * platnými číslicemi, jemuž sedí kontrolní součet, a platný český IBAN. Běžné „číslo/rok“ projde, i když mu součet sedí.
 *
 * | Text | Účet? |
 * |---|---|
 * | číslo účtu, s předčíslím (i s krátkým číslem 19-123/0600), s mezerami kolem „/“ a „-“, IBAN po čtveřicích i bez mezer | ano |
 * | číslování faktur 123/2025, smlouva 35/2026, č. p. 860/2004 (součet sedí, krátké) | ne |
 * | šest a víc číslic před „/RRRR“ se součtem, který náhodou sedí (rodné číslo, č. j.) | ano: vědomý kompromis, viz AccountNumberMentions |
 * | dlouhé číslo se špatným součtem, rozměr 1100/2000, neplatný IBAN | ne |
 */

it('pozná číslo účtu a český IBAN', function (string $text) {
    expect(AccountNumberMentions::in($text))->toBeTrue();
})->with([
    'číslo ve větě' => ['Platí se mu na 2000145399/0800.'],
    's předčíslím' => ['Účet 19-2000145399/0800, prosím.'],
    'předčíslí s krátkým číslem' => ['Platí na 19-123/0600.'],
    'mezery kolem lomítka' => ['účet 2000145399 / 0800'],
    'mezery kolem pomlčky' => ['19 - 2000145399/0800'],
    'IBAN po čtveřicích' => ['IBAN CZ79 0800 0000 0020 0014 5399'],
    'IBAN bez mezer' => ['cz7908000000002000145399'],
    'vědomý kompromis: rodné číslo se sedícím součtem' => ['Rodné číslo 850101/1234.'],
]);

it('běžné číslo s lomítkem za účet nebere', function (string $text) {
    expect(AccountNumberMentions::in($text))->toBeFalse();
})->with([
    'číslování faktur' => ['Faktury číslujeme 123/2025.'],
    'smlouva' => ['Smlouva č. 35/2026 platí do konce roku.'],
    'číslo popisné' => ['Bydlí v domě č. p. 860/2004.'],
    'rozměr' => ['Dlaždice 1100/2000 bere jen od Siko.'],
    'dlouhé se špatným součtem' => ['Účet 2000145398/0800.'],
    'neplatný IBAN' => ['CZ00 0800 0000 0020 0014 5399'],
]);
