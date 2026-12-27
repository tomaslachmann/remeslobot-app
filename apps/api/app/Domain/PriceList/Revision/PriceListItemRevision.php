<?php

namespace App\Domain\PriceList\Revision;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Events\EventType;
use App\Domain\PriceList\Actions\CorrectPriceListItem;
use App\Domain\PriceList\Actions\EditConfirmedPriceListItem;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\Units\Unit;

/**
 * Nová podoba položky ceníku (název, jednotka, cena, sazba) ověřená stejně jako při přidání, a její zápis. Jediné místo
 * kontrol a zápisu pro opravu nepotvrzené ({@see CorrectPriceListItem}) i úpravu potvrzené položky
 * ({@see EditConfirmedPriceListItem}); stav položky nemění, původ jen s cenou ({@see PriceListItem::price()}).
 */
final readonly class PriceListItemRevision
{
    private function __construct(
        public string $name,
        public Unit $unit,
        public int $unitPrice,
        public ?string $vatCode,
    ) {}

    /**
     * @throws Rejection `invalid_name`, `unit_not_listed`, `invalid_price` a odmítnutí sazby z {@see PriceListItem::assertVatCode()}
     */
    public static function of(string $name, string $unit, int $unitPrice, ?string $vatCode): self
    {
        $revision = new self(PriceListItem::assertName($name), PriceListItem::assertUnit($unit), $unitPrice, $vatCode);
        PriceListItem::assertPrice($unitPrice);
        PriceListItem::assertVatCode($vatCode);

        return $revision;
    }

    /** Liší se od toho, co položka už má? */
    public function changes(PriceListItem $item): bool
    {
        return $this->name !== $item->name || $this->unit !== $item->unit || $this->unitPrice !== $item->unit_price || $this->vatCode !== $item->vat_code;
    }

    /**
     * Zapíše novou podobu do položky pod zámkem, s událostí `$event` (předchozí i nové hodnoty, název jen jako
     * `renamed`, ADR 0040), a posune verzi. `$origin` je původ ceny, kterou podoba přináší.
     *
     * @param  class-string<EventType>  $event
     *
     * @throws Rejection `price_list_item_exists`
     */
    public function apply(ActionContext $context, PriceListItem $item, string $event, PriceListItemOrigin $origin): void
    {
        PriceListItem::assertUnique($context, $this->name, $this->unit, except: $item->id);

        $payload = [
            'renamed' => $this->name !== $item->name,
            'unit' => $this->unit->value,
            'previous_unit' => $item->unit->value,
            'unit_price' => $this->unitPrice,
            'previous_unit_price' => $item->unit_price,
            'vat_code' => $this->vatCode,
            'previous_vat_code' => $item->vat_code,
        ];
        $item->name = $this->name;
        $item->price($this->unit, $this->unitPrice, $origin);
        $item->vat_code = $this->vatCode;
        $item->save();
        $context->record($event, $item->id, $payload);
        AggregateVersion::advance($item, $item->version);
    }
}
