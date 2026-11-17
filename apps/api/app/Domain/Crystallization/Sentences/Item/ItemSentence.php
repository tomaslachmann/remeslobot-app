<?php

namespace App\Domain\Crystallization\Sentences\Item;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Rules\Price\PriceNotPerUnitRule;
use App\Domain\Crystallization\Rules\Price\SaidPriceCheck;
use App\Domain\Crystallization\Sentences\BlockProposal;
use App\Domain\Crystallization\Sentences\CheckedSentence;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Crystallization\Sentences\Shared\RuledSentence;
use App\Domain\Crystallization\Sentences\Shared\SharedSlots;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Values\Price\PriceOrigin;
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
 * Řečená cena, která se od ceníku liší, je po domluvení otázka „Kterou cenu?“ ({@see SaidPriceCheck},
 * návrh §3.4). Návrh je zatím jen nová cena existující položky: každý řádek, u kterého řemeslník
 * zvolil „změnit ceník“, je vlastní návrh „Změň ceník“ (#107), podepsaný souhlasem. Rozdíl ceny
 * sám návrh nezaloží (#1162).
 * TODO(#524): volná položka (nepotvrzená položka a „Uložit do ceníku?“, výchozí sazba firmy);
 * do té doby řádek s volnou položkou návrh nemá.
 */
final readonly class ItemSentence extends RuledSentence implements CheckedSentence
{
    public const string NAME = 'item';

    public function __construct(private ValueKinds $values, private SaidPriceCheck $saidPrices) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function slots(): SentenceSlots
    {
        return new SentenceSlots([], SharedSlots::PRICED_ROW, SharedSlots::PRICED_ROW_LABELS);
    }

    public function checked(Block $block): Block
    {
        return $this->saidPrices->checked($block);
    }

    /**
     * Každý řádek s potvrzenou položkou z ceníku a cenou za jednotku, u které řemeslník zvolil
     * „změnit ceník“ ({@see PriceOrigin::PriceListChange}) a která se od ceníku liší, je návrh
     * „Změň ceník“ na verzi položky, kterou řemeslník viděl. Jiná řečená jednotka je jiná položka
     * ({@see PriceListItem::matchesUnit()}), změna ceny to není.
     */
    public function proposals(Block $block): array
    {
        /** @var list<array{row_id: string, item: array<string, mixed>|null, unit: array<string, mixed>|null, price: array<string, mixed>|null}> $lines */
        $lines = $this->content($block)['lines'];

        return array_values(array_filter(array_map($this->priceChange(...), $lines)));
    }

    /** @param  array{row_id: string, item: array<string, mixed>|null, unit: array<string, mixed>|null, price: array<string, mixed>|null}  $line */
    private function priceChange(array $line): ?BlockProposal
    {
        $itemId = $line['item'] === null ? null : $this->values->reference(new SlotValue($line['item']))?->id;
        $change = ($line['price']['relation'] ?? null) === PriceValue::PER_UNIT && PriceOrigin::of($line['price']) === PriceOrigin::PriceListChange;
        $amount = $change ? $line['price']['amount'] ?? null : null;
        $item = $itemId === null ? null : PriceListItem::confirmed()->find($itemId);
        $unit = $line['unit']['value'] ?? null;

        if ($item === null || ! is_int($amount) || $item->unit_price === $amount || ! $item->matchesUnit(is_string($unit) ? $unit : null)) {
            return null;
        }

        return new BlockProposal($line['row_id'], ChangePriceListItemPriceCommand::NAME, [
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
