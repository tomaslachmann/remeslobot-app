<?php

use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use Tests\TestCase;

/*
 * Jméno slotu pro řemeslníka (#268, zakladatel 4. 11. 2026): otázka na opravu se dvěma sloty se
 * ptá jmény slotů („Mám změnit komu, nebo k čemu?“), takže ho má každý slot i pole řádku.
 */

uses(TestCase::class);

it('slot bez jména pro řemeslníka druh věty nesloží', function () {
    new SentenceSlots(['who' => ['person'], 'about' => ['text']], [], ['who' => 'komu']);
})->throws(InvalidArgumentException::class, 'about');

it('jméno slotu v řádku je jméno jeho pole; slot, který druh nemá, jméno nemá', function () {
    $slots = new SentenceSlots(['who' => ['person']], ['price' => ['price']], ['who' => 'komu', 'price' => 'cenu']);

    expect($slots->label('who'))->toBe('komu')
        ->and($slots->label(RowSlot::key('r1', 'price')))->toBe('cenu')
        ->and($slots->label('about'))->toBeNull();
});

it('každý registrovaný druh věty dá jméno každému svému slotu', function () {
    foreach (app(SentenceKinds::class)->all() as $kind) {
        expect($kind->slots())->toBeInstanceOf(SentenceSlots::class);
    }
});
