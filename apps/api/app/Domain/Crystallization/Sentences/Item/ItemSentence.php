<?php

namespace App\Domain\Crystallization\Sentences\Item;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Rules\Price\PriceNotPerUnitRule;
use App\Domain\Crystallization\Sentences\BlockProposal;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Crystallization\Sentences\Shared\RuledSentence;
use App\Domain\Crystallization\Sentences\Shared\SharedSlots;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Values\Price\PriceValue;
use App\Domain\Crystallization\Values\ValueKinds;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\Proposals\Commands\ChangePriceListItemPrice\ChangePriceListItemPriceCommand;

/**
 * Položka ceníku (CONTEXT: Položka ceníku; příběh 95): řádky s položkou, jednotkou a cenou
 * („přidej kotvení lišt za 40 za metr a přechodku za 150 za kus“). Do ceníku jde jen cena
 * za jednotku.
 *
 * Výklad „položky“ z rozhodnutí zakladatele 2. 11. 2026 jako položky ceníku je dočasné
 * rozhodnutí manažera (PR #454), které ještě potvrdí zakladatel. Kdyby šlo o řádek dokladu,
 * vrátí se jen tento modul; jinde na něm nic nezávisí.
 *
 * Návrh je zatím jen nová cena existující položky: „Změň ceník“ (#107), podepsaný souhlasem.
 * TODO(#524): volná položka (nepotvrzená položka a „Uložit do ceníku?“, kód sazby firmy) a blok
 * s víc řádky; do té doby takový blok návrh nemá.
 */
final readonly class ItemSentence extends RuledSentence
{
    public const string NAME = 'item';

    public function __construct(private ValueKinds $values) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function slots(): SentenceSlots
    {
        return new SentenceSlots([], SharedSlots::PRICED_ROW, SharedSlots::PRICED_ROW_LABELS);
    }

    /**
     * Jeden řádek s potvrzenou položkou z ceníku a řečenou cenou za jednotku, která se od ceníku
     * liší, je návrh „Změň ceník“ na verzi položky, kterou řemeslník viděl. Jiná řečená jednotka
     * je jiná položka (název a jednotka jsou v ceníku unikátní), změna ceny to není.
     */
    public function proposal(Block $block): ?BlockProposal
    {
        $lines = $block->rowValues(array_keys($this->slots()->rowFields));

        if (count($lines) !== 1) {
            return null;
        }
        /** @var array{item: array<string, mixed>|null, unit: array<string, mixed>|null, price: array<string, mixed>|null} $line */
        $line = $lines[0];
        $itemId = $line['item'] === null ? null : $this->values->reference(new SlotValue($line['item']));
        $amount = ($line['price']['relation'] ?? null) === PriceValue::PER_UNIT ? $line['price']['amount'] ?? null : null;
        $item = $itemId === null ? null : PriceListItem::confirmed()->find($itemId);

        if ($item === null || ! is_int($amount) || $item->unit_price === $amount
            || ($line['unit'] !== null && ($line['unit']['value'] ?? null) !== $item->unit->value)) {
            return null;
        }

        return new BlockProposal(ChangePriceListItemPriceCommand::NAME, [
            'item_id' => $item->id,
            'expected_version' => $item->version,
            'unit_price' => $amount,
            'origin' => PriceListItemOrigin::Dictation->value,
        ]);
    }

    protected function rules(): array
    {
        return ['price' => [new PriceNotPerUnitRule]];
    }
}
