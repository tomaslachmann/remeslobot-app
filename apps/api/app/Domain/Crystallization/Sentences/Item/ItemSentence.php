<?php

namespace App\Domain\Crystallization\Sentences\Item;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Rules\Price\PriceNotPerUnitRule;
use App\Domain\Company\Company;
use App\Domain\Company\Vat\DefaultVatCode;
use App\Domain\Crystallization\Sentences\BlockProposal;
use App\Domain\Crystallization\Sentences\BlockWrite;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Crystallization\Sentences\Shared\RuledSentence;
use App\Domain\Crystallization\Sentences\Shared\SharedSlots;
use App\Domain\Crystallization\Sentences\WritesBeforeProposals;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotState;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Values\FreeItem\FreeItemValue;
use App\Domain\Crystallization\Values\Price\PriceOrigin;
use App\Domain\Crystallization\Values\Price\PriceValue;
use App\Domain\Crystallization\Values\ValueKinds;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\PriceList\Actions\AddPriceListItem;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\Proposals\Commands\ChangePriceListItemPrice\ChangePriceListItemPriceCommand;
use App\Domain\Proposals\Commands\ConfirmPriceListItem\ConfirmPriceListItemCommand;
use App\Domain\Units\Unit;

/**
 * Položka ceníku (CONTEXT: Položka ceníku; příběh 95): řádky s položkou, jednotkou a cenou
 * („přidej kotvení lišt za 40 za metr a přechodku za 150 za kus“). Do ceníku jde jen cena
 * za jednotku.
 *
 * Výklad „položky“ z rozhodnutí zakladatele 2. 11. 2026 jako položky ceníku je dočasné
 * rozhodnutí manažera (PR #454), které ještě potvrdí zakladatel. Kdyby šlo o řádek dokladu,
 * vrátí se jen tento modul; jinde na něm nic nezávisí.
 *
 * Řečená cena za jednotku, která se liší od ceny potvrzené položky ceníku, je po domluvení otázka
 * „Kterou cenu?“ (návrh §3.4, #1162): kód nic nepřepočítá a nabídne cenu ceníku, řečenou cenu
 * jednorázově a změnu ceníku ({@see PriceOrigin}). Návrh je zatím jen nová cena existující
 * položky: každý řádek, u kterého řemeslník zvolil „změnit ceník“, je vlastní návrh „Změň ceník“
 * (#107), podepsaný souhlasem. Rozdíl ceny sám návrh nezaloží. Porovnávají se jen strukturované
 * hodnoty; jiná řečená jednotka je jiná položka ({@see PriceListItem::matchesUnit()}).
 *
 * Řádek s volnou položkou se zapíše jako nepotvrzená položka ceníku a návrh „Uložit do ceníku?“ ji potvrdí
 * ({@see writes()}; zakladatel 5. 11. 2026: „Zapsat a nechat potvrdit (Recommended)“).
 */
final readonly class ItemSentence extends RuledSentence implements WritesBeforeProposals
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
     * Otázka „Kterou cenu?“ u každého řádku, jehož řečená cena se liší od ceníku. Řádek s nejasnou
     * položkou nebo jednotkou čeká na odpověď na ni (porovnání na obou závisí); cena, kterou
     * řemeslník už zvolil (má `origin`), se znovu neptá. Pásmo věrohodnosti se nepoužívá. Čte
     * ceník ve firmě z kontextu.
     */
    public function blockQuestions(Block $block): array
    {
        $questions = [];

        foreach ($this->lines($block) as $line) {
            $unclear = array_filter(['item', 'unit'], fn (string $field) => $block->slot(RowSlot::key($line['row_id'], $field))->state === SlotState::Unclear);
            $listed = $unclear !== [] || PriceOrigin::of($line['price']) !== null ? null : $this->listedPrice($line);

            if ($listed !== null && $line['price'] !== null) {
                $questions[] = self::question(RowSlot::key($line['row_id'], 'price'), new SlotValue($line['price']), ...$listed);
            }
        }

        return $questions;
    }

    /**
     * Každý řádek, u kterého řemeslník zvolil „změnit ceník“ ({@see PriceOrigin::PriceListChange})
     * a cena se od ceníku liší, je návrh „Změň ceník“ na verzi položky, kterou řemeslník viděl.
     */
    public function proposals(Block $block): array
    {
        $proposals = [];

        foreach ($this->lines($block) as $line) {
            $listed = PriceOrigin::of($line['price']) === PriceOrigin::PriceListChange ? $this->listedPrice($line) : null;

            if ($listed !== null) {
                [$item, $amount] = $listed;
                $proposals[] = new BlockProposal($line['row_id'], ChangePriceListItemPriceCommand::NAME, [
                    'item_id' => $item->id,
                    'expected_version' => $item->version,
                    'unit_price' => $amount,
                    'origin' => PriceListItemOrigin::Dictation->value,
                ]);
            }
        }

        return $proposals;
    }

    /**
     * Každý řádek s volnou položkou, jednotkou ze seznamu a cenou za jednotku je nepotvrzená položka ceníku
     * s původem `dictation` a výchozí sazbou firmy ({@see DefaultVatCode}) a z ní návrh „Uložit do ceníku?“.
     * Název je, jak ho model vrátil (`said_name`); kód ho neupravuje, řemeslník ho vidí na kartě. Cena za celý
     * řádek nebo řádek bez jednotky položku nedá: cenu za jednotku kód nedopočítává. Položku se stejným názvem
     * a jednotkou akce odmítne, návrh pak nevznikne.
     */
    public function writes(Block $block): array
    {
        $vatCode = DefaultVatCode::for(Company::current()->vat_payer);
        $writes = [];

        foreach ($this->lines($block) as $line) {
            $name = ($line['item']['kind'] ?? null) === FreeItemValue::NAME ? $line['item']['said_name'] ?? null : null;
            $unit = Unit::tryFrom(is_string($line['unit']['value'] ?? null) ? $line['unit']['value'] : '');
            $amount = ($line['price']['relation'] ?? null) === PriceValue::PER_UNIT ? $line['price']['amount'] ?? null : null;

            if (is_string($name) && $unit !== null && is_int($amount)) {
                $writes[] = new BlockWrite($line['row_id'], new AddPriceListItem($name, $unit->value, $amount, $vatCode, PriceListItemOrigin::Dictation), fn (array $added) => new BlockProposal($line['row_id'], ConfirmPriceListItemCommand::NAME, [
                    'item_id' => $added['item_id'],
                    'expected_version' => $added['version'],
                    'vat_code' => $vatCode,
                ]));
            }
        }

        return $writes;
    }

    protected function rules(): array
    {
        return ['price' => [new PriceNotPerUnitRule]];
    }

    /** @return list<array{row_id: string, item: array<string, mixed>|null, unit: array<string, mixed>|null, price: array<string, mixed>|null}> */
    private function lines(Block $block): array
    {
        /** @var list<array{row_id: string, item: array<string, mixed>|null, unit: array<string, mixed>|null, price: array<string, mixed>|null}> */
        return $this->content($block)['lines'];
    }

    /**
     * Potvrzená položka ceníku řádku a řečená cena za jednotku, když se od ceny položky liší
     * v jednotce položky; jinak `null`.
     *
     * @param  array{row_id: string, item: array<string, mixed>|null, unit: array<string, mixed>|null, price: array<string, mixed>|null}  $line
     * @return array{PriceListItem, int}|null
     */
    private function listedPrice(array $line): ?array
    {
        $itemId = $line['item'] === null ? null : $this->values->reference(new SlotValue($line['item']))?->id;
        $amount = ($line['price']['relation'] ?? null) === PriceValue::PER_UNIT ? $line['price']['amount'] ?? null : null;
        $item = $itemId === null ? null : PriceListItem::confirmed()->find($itemId);
        $unit = $line['unit']['value'] ?? null;

        if ($item === null || ! is_int($amount) || PriceValue::isListPrice($line['price'], $item->unit_price) || ! $item->matchesUnit(is_string($unit) ? $unit : null)) {
            return null;
        }

        return [$item, $amount];
    }

    private static function question(string $slot, SlotValue $price, PriceListItem $item, int $amount): SlotQuestion
    {
        $option = fn (int $optionAmount, PriceOrigin $origin) => new SlotValue(['amount' => $optionAmount, PriceOrigin::FIELD => $origin->value] + $price->data);

        return new SlotQuestion($slot, sprintf(
            '%s: v ceníku %s za %s, v diktátu %s. Kterou cenu?',
            $item->name,
            SpokenAmount::of($item->unit_price, $item->currency),
            $item->unit->label(),
            SpokenAmount::of($amount, $item->currency),
        ), [
            $option($item->unit_price, PriceOrigin::PriceList),
            $option($amount, PriceOrigin::Said),
            $option($amount, PriceOrigin::PriceListChange),
        ]);
    }
}
