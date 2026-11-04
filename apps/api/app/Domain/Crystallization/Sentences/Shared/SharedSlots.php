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

    /** Jméno slotu „kdo“ pro řemeslníka (zakladatel 4. 11. 2026). */
    public const array WHO_LABEL = [SentenceSlots::WHO => 'komu'];

    /** Pole řádku s položkou: položka ceníku nebo volná, jednotka, řečená cena (faktura, položka ceníku). */
    public const array PRICED_ROW = [
        'item' => [ItemValue::NAME, FreeItemValue::NAME],
        'unit' => [UnitValue::NAME],
        'price' => [PriceValue::NAME],
    ];

    /** Jména polí řádku s položkou pro řemeslníka. */
    public const array PRICED_ROW_LABELS = ['item' => 'položku', 'unit' => 'jednotku', 'price' => 'cenu'];
}
