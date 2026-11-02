<?php

use App\Domain\Actions\Actor;
use App\Domain\Proposals\Actions\AnswerSignedProposal;
use App\Domain\Proposals\Internal\PayloadHash;
use Tests\Support\Contracts;

/*
 * Otisk obsahu návrhu a podepsaná zpráva souhlasu odpovídají sdíleným vektorům
 * v `packages/contracts/signatures/proposal-answer.json`, podle kterých podepisuje telefon (#50).
 */

it('otisk obsahu a podepsaná zpráva odpovídají vektorům pro telefon', function () {
    /** @var array{vectors: list<array{company_id: string, proposal_id: string, payload: array<string, mixed>, payload_hash: string, decision: array<string, mixed>, signed_message: string}>} $file */
    $file = json_decode(Contracts::read('signatures/proposal-answer.json'), true, flags: JSON_THROW_ON_ERROR);

    foreach ($file['vectors'] as $vector) {
        $answer = new AnswerSignedProposal($vector['proposal_id'], $vector['decision'], $vector['payload_hash'], 'podpis');

        expect(PayloadHash::of($vector['payload']))->toBe($vector['payload_hash'])
            ->and($answer->signedMessage(Actor::tradesman($vector['company_id'], (string) str()->uuid())))->toBe($vector['signed_message']);
    }
});
