<?php

namespace App\Domain\PriceList\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\PriceList\Events\PriceListItemEdited;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\PriceList\Revision\PriceListItemRevision;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Support\Json\CanonicalJson;

/**
 * Úprava potvrzené položky ceníku (#525): název, jednotka nebo sazba DPH. Zakladatel 8. 12. 2026: „Ano, operace
 * úpravy“, „Nová akce pro změnu názvu, jednotky nebo DPH potvrzené položky, s podpisem jako změna ceny. Starší nabídky
 * a doklady si drží svůj snímek.“ Proto podpis zařízení jako {@see ChangePriceListItemPrice}; položka zůstává
 * potvrzená, podpis je potvrzení. Kontroly a zápis jsou společné s opravou nepotvrzené ({@see PriceListItemRevision}).
 *
 * Cena se mění jen {@see ChangePriceListItemPrice}, s jednou výjimkou: změna jednotky vyžaduje v témže volání cenu
 * v nové jednotce (`unit_price_required`), aby se položka tiše nepřecenila (40 Kč/m by se stalo 40 Kč/m²). Cena bez
 * změny jednotky je `unit_price_not_allowed`. Stejná podoba není změna: bez události a bez posunu verze (`unchanged`).
 *
 * Řádky odeslaných nabídek a vystavených dokladů mají vlastní snímek a úprava na ně nesahá. Z rozhovoru vede sem karta
 * „Změnit v ceníku?“ (příkaz `edit_confirmed_price_list_item`, {@see self::fromApproved()}).
 * Vždy kartou s podpisem, i po povolení peněz, proto bez `GrantReplacesSignature` (zakladatel 25. 11. 2026: „Vždy
 * kartou s Face ID (Doporučeno)“, #1617).
 */
final readonly class EditConfirmedPriceListItem implements ConcernsNoCustomer, CustomerNever, ExpectsVersion, RequiresSignature, WithoutArea
{
    public const string EDITED = 'edited';

    public const string UNCHANGED = 'unchanged';

    /** @param  int|null  $unitPrice  cena v nové jednotce; jen se změnou jednotky */
    private function __construct(
        public string $itemId,
        public int $expectedVersion,
        public string $name,
        public string $unit,
        public ?string $vatCode,
        public ?int $unitPrice,
        public ?string $approvedMessage = null,
    ) {}

    /** Přímá úprava: zařízení podepisuje obsah akce. */
    public static function direct(string $itemId, int $expectedVersion, string $name, string $unit, ?string $vatCode, ?int $unitPrice = null): self
    {
        return new self($itemId, $expectedVersion, $name, $unit, $vatCode, $unitPrice);
    }

    /**
     * Úprava ze schváleného návrhu: vstup i podepsaná zpráva jsou z téhož návrhu, takže souhlas nejde přenést na jinou
     * položku ani podobu; zvenku zprávu souhlasu předat nejde. Vstup ověřil modul příkazu při vzniku návrhu.
     */
    public static function fromApproved(ApprovedCommand $command): self
    {
        /** @var array{item_id: string, expected_version: int, name: string, unit: string, vat_code: string|null, unit_price: int|null} $input */
        $input = $command->input;

        return new self($input['item_id'], $input['expected_version'], $input['name'], $input['unit'], $input['vat_code'], $input['unit_price'], $command->signedMessage());
    }

    /**
     * @throws Rejection `not_a_member`, `item_retired`, `item_unconfirmed`, `unit_price_required`,
     *                   `unit_price_not_allowed`, odmítnutí {@see PriceListItemRevision::of()}, `price_list_item_exists`
     */
    public function handle(ActionContext $context): array
    {
        $item = PriceListItem::lockForChange($context, $this->itemId, $this->expectedVersion);
        $revision = $this->revisionOf($item);
        if ($revision === null) {
            return ['item_id' => $item->id, 'version' => $item->version, 'outcome' => self::UNCHANGED];
        }
        // Úpravu potvrzené položky vede jen rozhovor, cenu v nové jednotce řekl řemeslník.
        $revision->apply($context, $item, PriceListItemEdited::class, PriceListItemOrigin::Conversation);

        return ['item_id' => $item->id, 'version' => $item->version, 'outcome' => self::EDITED];
    }

    /**
     * Nová podoba položky `$item`, nebo `null`, když ji položka už má. Stejnou kontrolu dělá akce i návrh
     * `edit_confirmed_price_list_item`, aby neproveditelný návrh nečekal na souhlas.
     *
     * @throws Rejection `item_retired`, `item_unconfirmed`, `unit_price_required`, `unit_price_not_allowed`,
     *                   odmítnutí {@see PriceListItemRevision::of()}
     */
    public function revisionOf(PriceListItem $item): ?PriceListItemRevision
    {
        $item->assertNotRetired();
        if ($item->state === PriceListItemState::Unconfirmed) {
            throw new Rejection('item_unconfirmed', 'Položka ještě není potvrzená.');
        }
        $unit = PriceListItem::assertUnit($this->unit);
        if ($unit !== $item->unit && $this->unitPrice === null) {
            throw new Rejection('unit_price_required', 'Se změnou jednotky potřebuju i cenu v nové jednotce.');
        }
        if ($unit === $item->unit && $this->unitPrice !== null) {
            throw new Rejection('unit_price_not_allowed', 'Cenu bez změny jednotky měň změnou ceny.');
        }
        $revision = PriceListItemRevision::of($this->name, $this->unit, $this->unitPrice ?? $item->unit_price, $this->vatCode);

        return $revision->changes($item) ? $revision : null;
    }

    public function signedMessage(Actor $actor): string
    {
        return $this->approvedMessage ?? CanonicalJson::encode([
            'action' => 'edit_confirmed_price_list_item',
            'company_id' => strtolower($actor->companyId ?? ''),
            'item_id' => strtolower($this->itemId),
            'expected_version' => $this->expectedVersion,
            'name' => $this->name,
            'unit' => $this->unit,
            'vat_code' => $this->vatCode,
            'unit_price' => $this->unitPrice,
        ]);
    }
}
