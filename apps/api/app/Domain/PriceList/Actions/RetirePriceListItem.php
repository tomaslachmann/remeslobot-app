<?php

namespace App\Domain\PriceList\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\PriceList\Events\PriceListItemRetired;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Support\Json\CanonicalJson;

/**
 * Vyřadí položku z ceníku (#525, story #524 UC-5): stav, ne smazání (ADR 0038). Vyřazená položka nejde do kontextu
 * ani zákazníkovi a nepočítá se z ní (čtenáři berou jen potvrzené, {@see PriceListItem::confirmed()}); řádky nabídek
 * a dokladů, které na ni odkazují, drží svou cenu a odkaz dál platí. Stejný název a jednotku jde potom přidat znovu.
 *
 * Potvrzenou položku řemeslník vyřadí kartou s Face ID (zakladatel 25. 11. 2026), proto podpis zařízení jako změna
 * ceny. Vyřadit jde i nepotvrzenou, stejnou akcí s podpisem: jedna akce má jednu třídu rizika a vyřazení nepotvrzené
 * bez podpisu nikdo nerozhodl. Vrátit vyřazenou položku nejde: cesta zpět je přidat ji znovu (UC-5).
 *
 * Z rozhovoru vede sem karta „Vyřadit z ceníku?“ (příkaz `retire_price_list_item`, {@see self::fromApproved()}).
 *
 * Vždy kartou s podpisem, i po povolení peněz, proto bez `GrantReplacesSignature` (zakladatel 25. 11. 2026: „Vždy
 * kartou s Face ID (Doporučeno)“, #1617).
 */
final readonly class RetirePriceListItem implements ConcernsNoCustomer, CustomerNever, ExpectsVersion, RequiresSignature, WithoutArea
{
    private function __construct(
        public string $itemId,
        public int $expectedVersion,
        public ?string $approvedMessage = null,
    ) {}

    /** Přímé vyřazení: zařízení podepisuje obsah akce. */
    public static function direct(string $itemId, int $expectedVersion): self
    {
        return new self($itemId, $expectedVersion);
    }

    /**
     * Vyřazení ze schváleného návrhu: vstup i podepsaná zpráva jsou z téhož návrhu, takže souhlas nejde přenést na jinou
     * položku; zvenku zprávu souhlasu předat nejde. Vstup ověřil modul příkazu při vzniku návrhu.
     */
    public static function fromApproved(ApprovedCommand $command): self
    {
        /** @var array{item_id: string, expected_version: int} $input */
        $input = $command->input;

        return new self($input['item_id'], $input['expected_version'], $command->signedMessage());
    }

    /** @throws Rejection `not_a_member`, `item_retired` */
    public function handle(ActionContext $context): array
    {
        $item = PriceListItem::lockForChange($context, $this->itemId, $this->expectedVersion);
        $item->assertNotRetired();

        $previous = $item->state;
        $item->state = PriceListItemState::Retired;
        $item->save();
        $context->record(PriceListItemRetired::class, $item->id, ['previous_state' => $previous->value]);
        AggregateVersion::advance($item, $item->version);

        return ['item_id' => $item->id, 'version' => $item->version];
    }

    public function signedMessage(Actor $actor): string
    {
        return $this->approvedMessage ?? CanonicalJson::encode([
            'action' => 'retire_price_list_item',
            'company_id' => strtolower($actor->companyId ?? ''),
            'item_id' => strtolower($this->itemId),
            'expected_version' => $this->expectedVersion,
        ]);
    }
}
