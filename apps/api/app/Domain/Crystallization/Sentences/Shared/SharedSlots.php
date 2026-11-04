<?php

namespace App\Domain\Crystallization\Sentences\Shared;

use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Crystallization\Values\FreeItem\FreeItemValue;
use App\Domain\Crystallization\Values\Item\ItemValue;
use App\Domain\Crystallization\Values\NewPerson\NewPersonValue;
use App\Domain\Crystallization\Values\Person\PersonValue;
use App\Domain\Crystallization\Values\Price\PriceValue;
use App\Domain\Crystallization\Values\Unit\UnitValue;

/** Definice slotů, které sdílí víc druhů vět, na jednom místě. */
final class SharedSlots
{
    /** Kdo: člověk z kontextu firmy, nebo nový (faktura, termín). */
    public const array WHO = [SentenceSlots::WHO => [PersonValue::NAME, NewPersonValue::NAME]];

    /** Pole řádku s položkou: položka ceníku nebo volná, jednotka, řečená cena (faktura, položka ceníku). */
    public const array PRICED_ROW = [
        'item' => [ItemValue::NAME, FreeItemValue::NAME],
        'unit' => [UnitValue::NAME],
        'price' => [PriceValue::NAME],
    ];
}
