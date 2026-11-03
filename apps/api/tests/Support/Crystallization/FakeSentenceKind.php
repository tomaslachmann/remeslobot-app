<?php

namespace Tests\Support\Crystallization;

use App\Domain\Crystallization\Sentences\SentenceKind;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;

/**
 * Modul druhu věty pro testy stabilizátoru: jediné pravidlo nad hodnotou udělá z hodnoty
 * {@see self::IMPLAUSIBLE} nejasný slot. Skutečné moduly a pravidla dodá #267.
 */
final class FakeSentenceKind implements SentenceKind
{
    public const string NAME = 'fake';

    public const string IMPLAUSIBLE = 'nevěrohodná';

    /** @var list<string> sloty, na které stabilizátor pravidla zavolal */
    public array $checked = [];

    public function name(): string
    {
        return self::NAME;
    }

    public function questionFor(string $slot, SlotValue $value): ?SlotQuestion
    {
        $this->checked[] = $slot;

        return $value->data === DictationRun::value(self::IMPLAUSIBLE)->data
            ? new SlotQuestion($slot, 'Pravidlo: hodnota není věrohodná.')
            : null;
    }
}
