<?php

use App\Domain\BusinessRegister\InvalidLegalForm;
use App\Domain\BusinessRegister\LegalForm;

it('kód právní formy ze tří číslic převezme beze změny', function (string $code) {
    expect(LegalForm::parse($code)->value)->toBe($code);
})->with(['101', '001', '999']);

it('kód jiného tvaru odmítne čistou chybou, ne až CHECK v databázi', function (string $code) {
    try {
        LegalForm::parse($code);
        $this->fail('Kód měl být odmítnut.');
    } catch (InvalidLegalForm $e) {
        expect($e->reasonCode)->toBe('invalid_legal_form')
            ->and($e->getMessage())->toBe(InvalidLegalForm::create()->getMessage());
    }
})->with(['', '10', '1234', '1A1', ' 101', "101\n", '١٠١']);
