<?php

use App\Domain\Proposals\CardConversation;
use App\Domain\Proposals\Types\Answer;

/*
 * Odpověď bez značek systému (#1811, review #1860 kolo 2 L1): `given` vrátí jen to, co řemeslník odpověděl; značku dohody,
 * jeho zprávy z tahu, slova, podle kterých Bára vybrala možnost, záznam, ve kterém je řekl, a znak čekajícího tahu zahodí.
 */

it('odpověď bez značek systému zůstane, jak je', function (array $answer) {
    expect(Answer::given($answer))->toBe($answer);
})->with([
    'možnost' => [['option' => 'zítra']],
    'rozhodnutí' => [['decision' => 'approve']],
    'vlastní slova' => [['text' => 'v pátek']],
]);

it('značky systému vedle odpovědi se zahodí', function () {
    $answer = ['option' => 'zítra', Answer::BY_AGREEMENT => true, Answer::MESSAGE => 'jo', Answer::SAID => 'jo, zítra', Answer::ENTRY => '0193f0c0-0000-7000-8000-000000000001', CardConversation::AWAITED => true];

    expect(Answer::given($answer))->toBe(['option' => 'zítra']);
});
