<?php

use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Documents\Types\Invoice\InvoiceType;

/*
 * Číslo dokladu (ADR 0048, rozhodnutí zakladatele 22. 11. 2026 v #48: „Faktura = VS, dobropis s D“): rok a pořadí
 * v řadě doplněné nulami na 10 číslic, dobropis s předponou D. Totéž číslo použijí ISDOC, PDF a VS.
 */

it('faktura má rok a pořadí na 10 číslic, stejné jako VS', function (int $year, int $number, string $expected) {
    expect((new InvoiceType)->documentNumber($year, $number))->toBe($expected);
})->with([
    'první v roce' => [2026, 1, '2026000001'],
    'patnáctá' => [2026, 15, '2026000015'],
    'poslední, která se vejde' => [2027, 999999, '2027999999'],
]);

it('dobropis má číslo ve tvaru faktury s předponou D', function () {
    expect((new CreditNoteType)->documentNumber(2026, 15))->toBe('D2026000015');
});

it('VS je jen číselná část čísla dokladu: u faktury celé číslo, u dobropisu bez D', function () {
    expect((new InvoiceType)->paymentReference(2026, 15))->toBe('2026000015')
        ->and((new CreditNoteType)->paymentReference(2026, 15))->toBe('2026000015');
});

it('pořadí nebo rok, které se do čísla nevejdou, jsou chyba, ne useknuté číslo', function (int $year, int $number) {
    expect(fn () => (new InvoiceType)->documentNumber($year, $number))->toThrow(LogicException::class)
        ->and(fn () => (new CreditNoteType)->documentNumber($year, $number))->toThrow(LogicException::class)
        ->and(fn () => (new CreditNoteType)->paymentReference($year, $number))->toThrow(LogicException::class);
})->with([
    'pořadí nad 999 999' => [2026, 1000000],
    'nulté pořadí' => [2026, 0],
    'rok s pěti číslicemi' => [10000, 1],
    'rok se třemi číslicemi' => [999, 1],
]);
