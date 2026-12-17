<?php

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Sentences\Invoice\InvoiceSentence;
use App\Domain\Crystallization\Sentences\Item\ItemSentence;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Slots\Slot;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Values\ValueKinds;
use App\Domain\Dictation\Passes\PassPrompt;
use App\Support\Time\Timezone;
use Tests\TestCase;

/*
 * Otázka průchodu diktátu (#758): Bára slyší den, datum i s rokem a čas v pásmu firmy, doslova.
 * Cenu v bloku vidí jako číslo v korunách, stejně jako ji vrací (#2059); blok ji drží v haléřích.
 */

uses(TestCase::class);

/** @return array<string, mixed> */
function passPrice(int|float $amount): array
{
    return ['kind' => 'price', 'amount' => $amount, 'relation' => 'per_unit'];
}

/**
 * Sloty bloku tak, jak je model v otázce průchodu vidí.
 *
 * @return list<array<string, mixed>>
 */
function passSlots(Block $block): array
{
    $system = app(PassPrompt::class)->system($block, new ValueContext(new DateTimeImmutable('2026-11-09T13:05:00Z'), Timezone::fromName('Europe/Prague')));

    return json_decode(substr($system, strpos($system, "Blok:\n") + 6), true, flags: JSON_THROW_ON_ERROR)['slots'];
}

it('otázka nese den, datum s rokem a čas v pásmu firmy', function (string $instant, string $timezone, string $spoken) {
    $system = (new PassPrompt(new SentenceKinds([]), app(ValueKinds::class)))->system(new Block, new ValueContext(new DateTimeImmutable($instant), Timezone::fromName($timezone)));

    expect($system)->toBe("Teď je {$spoken} (pásmo firmy {$timezone}).\n\nBlok:\n".'{"sentence_kind":null,"rows":[],"slots":[]}');
})->with([
    'zimní čas' => ['2026-11-09T13:05:00Z', 'Europe/Prague', 'pondělí 9. 11. 2026, 14:05'],
    'letní čas' => ['2026-07-15T06:30:00Z', 'Europe/Prague', 'středa 15. 7. 2026, 8:30'],
    'silvestr v UTC je ve firmě už nový rok' => ['2026-12-31T23:30:00Z', 'Europe/Prague', 'pátek 1. 1. 2027, 0:30'],
    'jiné pásmo' => ['2026-11-09T13:05:00Z', 'Asia/Tokyo', 'pondělí 9. 11. 2026, 22:05'],
]);

it('cenu z bloku v haléřích vidí model v korunách: hodnota, předchozí hodnota i možnosti otázky', function (int $stored, int|float $seen) {
    $key = RowSlot::key('r1', 'price');
    $slot = Slot::empty($key)->changed(new SlotValue(passPrice(100)))->corrected(new SlotValue(passPrice($stored)))
        ->unclear(new SlotQuestion($key, 'Kterou cenu?', [new SlotValue(['origin' => 'said'] + passPrice($stored))]));

    expect(passSlots(new Block([$slot], ['r1'], ItemSentence::NAME)))->toBe([[
        'slot' => $key,
        'state' => 'unclear',
        'value' => passPrice($seen),
        'question' => ['slot' => $key, 'question' => 'Kterou cenu?', 'options' => [['origin' => 'said'] + passPrice($seen)]],
        'previous_value' => passPrice(1),
        'frozen_after' => null,
    ]]);
})->with([
    'celé koruny' => [38000, 380],
    's haléři' => [38050, 380.5],
    'jeden haléř' => [1, 0.01],
    'nula' => [0, 0],
    'velká částka' => [123456789, 1234567.89],
]);

it('hodnota bez vlastní jednotky jde modelu beze změny', function () {
    $who = ['kind' => 'person', 'person_id' => 'p1', 'said' => 'Novák'];

    expect(passSlots(new Block([Slot::empty('who')->changed(new SlotValue($who))], [], InvoiceSentence::NAME))[0]['value'] ?? null)->toBe($who);
});
