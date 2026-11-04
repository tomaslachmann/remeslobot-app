<?php

namespace App\Domain\Crystallization\Sentences\Item;

use App\Domain\Crystallization\Rules\Price\PriceNotPerUnitRule;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Crystallization\Sentences\Shared\RuledSentence;
use App\Domain\Crystallization\Sentences\Shared\SharedSlots;

/**
 * Položka ceníku (CONTEXT: Položka ceníku; příběh 95): řádky s položkou, jednotkou a cenou
 * („přidej kotvení lišt za 40 za metr a přechodku za 150 za kus“). Do ceníku jde jen cena
 * za jednotku.
 *
 * Výklad „položky“ z rozhodnutí zakladatele 2. 11. 2026 jako položky ceníku je dočasné
 * rozhodnutí manažera (PR #454), které ještě potvrdí zakladatel. Kdyby šlo o řádek dokladu,
 * vrátí se jen tento modul; jinde na něm nic nezávisí.
 */
final readonly class ItemSentence extends RuledSentence
{
    public const string NAME = 'item';

    public function name(): string
    {
        return self::NAME;
    }

    public function slots(): SentenceSlots
    {
        return new SentenceSlots([], SharedSlots::PRICED_ROW, SharedSlots::PRICED_ROW_LABELS);
    }

    protected function rules(): array
    {
        return ['price' => [new PriceNotPerUnitRule]];
    }
}
