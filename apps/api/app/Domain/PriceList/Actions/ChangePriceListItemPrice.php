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
use App\Domain\PriceList\Check\PriceListCheck;
use App\Domain\PriceList\Events\PriceListItemPriceChanged;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Support\Json\CanonicalJson;

/**
 * Nová cena položky s původem; stará zůstává v logu událostí. Stav položky se nemění: nepotvrzená
 * tím potvrzená nebude. Řečenou cenu tahle akce sama nikdy nepřepíše: z diktátu sem vede jen
 * návrh „Změň ceník“, který řemeslník potvrdí podpisem (#107, příkaz `change_price_list_item_price`).
 *
 * Podepisuje se vlastní obsah akce. Akce ze schváleného návrhu ({@see self::fromApproved()}) nese
 * zprávu, kterou zařízení podepsalo při souhlasu; zvenku ji jinak předat nejde.
 *
 * Blok, který počítal starou cenou, akce neřeší: rozdíl má poznat akce, která blok přijímá
 * ({@see PriceListCheck}, #99), a zeptat se; TODO(#51): dnes blok žádná akce nepřijímá. Koncept faktury drží
 * ceny, které řemeslník viděl, a změna ceníku je nemění (#1488). Jiné dopady na rozpracované nabídky a doklady
 * zakladatel nerozhodl, akce na ně nesahá.
 * Vždy kartou s podpisem, i po povolení peněz, proto bez `GrantReplacesSignature` (zakladatel 25. 11. 2026: „Vždy
 * kartou s Face ID (Doporučeno)“, #1617).
 */
final readonly class ChangePriceListItemPrice implements ConcernsNoCustomer, CustomerNever, ExpectsVersion, RequiresSignature, WithoutArea
{
    private function __construct(
        public string $itemId,
        public int $expectedVersion,
        public int $unitPrice,
        public PriceListItemOrigin $origin,
        public ?string $approvedMessage = null,
    ) {}

    /** Přímá změna: zařízení podepisuje obsah akce. */
    public static function direct(string $itemId, int $expectedVersion, int $unitPrice, PriceListItemOrigin $origin): self
    {
        return new self($itemId, $expectedVersion, $unitPrice, $origin);
    }

    /**
     * Změna ze schváleného návrhu: vstup i podepsaná zpráva jsou z téhož návrhu, takže souhlas
     * nejde přenést na jinou položku ani cenu. Vstup ověřil modul příkazu při vzniku návrhu.
     */
    public static function fromApproved(ApprovedCommand $command): self
    {
        /** @var array{item_id: string, expected_version: int, unit_price: int, origin: string} $input */
        $input = $command->input;

        return new self($input['item_id'], $input['expected_version'], $input['unit_price'], PriceListItemOrigin::from($input['origin']), $command->signedMessage());
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $item = PriceListItem::lockForChange($context, $this->itemId, $this->expectedVersion);
        $item->assertPriceChange($this->unitPrice);

        $payload = [
            'unit_price' => $this->unitPrice,
            'previous_unit_price' => $item->unit_price,
            'origin' => $this->origin->value,
            'previous_origin' => $item->origin->value,
        ];
        $item->unit_price = $this->unitPrice;
        $item->origin = $this->origin;
        $item->save();
        $context->record(PriceListItemPriceChanged::class, $item->id, $payload);
        AggregateVersion::advance($item, $item->version);

        return ['item_id' => $item->id, 'version' => $item->version, 'unit_price' => $item->unit_price];
    }

    public function signedMessage(Actor $actor): string
    {
        return $this->approvedMessage ?? CanonicalJson::encode([
            'action' => 'change_price_list_item_price',
            'company_id' => strtolower($actor->companyId ?? ''),
            'item_id' => strtolower($this->itemId),
            'expected_version' => $this->expectedVersion,
            'unit_price' => $this->unitPrice,
            'origin' => $this->origin->value,
        ]);
    }
}
