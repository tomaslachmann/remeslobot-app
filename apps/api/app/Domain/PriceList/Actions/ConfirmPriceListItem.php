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
use App\Domain\PriceList\Events\PriceListItemConfirmed;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Support\Json\CanonicalJson;

/**
 * Řemeslník položku potvrdil: od té chvíle je v ceníku a parťák z ní smí počítat. Je to změna
 * ceníku, proto podpis zařízení; jinak by přidání a nepodepsané potvrzení obešlo podepsanou změnu
 * ceny. Podpis se váže na verzi, kterou řemeslník viděl, takže platí jen pro tu cenu. Sazba se
 * kontroluje znovu: firma se od přidání mohla stát plátcem.
 *
 * Potvrzení z návrhu „Uložit do ceníku?“ ({@see self::fromApproved()}, příkaz
 * `confirm_price_list_item`) nese sazbu z karty: zakladatel 17. 11. 2026 „Výchozí sazba firmy
 * (Recommended)“, sazba je vidět v návrhu a řemeslník ji při potvrzení může změnit. Jiná sazba
 * než u položky se zapíše spolu s potvrzením; otisk podepsaného návrhu ji obsahuje.
 *
 * Vždy kartou s podpisem, i po povolení peněz, proto bez `GrantReplacesSignature` (zakladatel 25. 11. 2026: „Vždy
 * kartou s Face ID (Doporučeno)“, #1617).
 */
final readonly class ConfirmPriceListItem implements ConcernsNoCustomer, CustomerNever, ExpectsVersion, RequiresSignature, WithoutArea
{
    /**
     * @param  string|null  $vatCode  sazba z karty; platí jen se zprávou souhlasu
     * @param  string|null  $approvedMessage  zpráva podepsaná při souhlasu s návrhem; bez ní zůstane sazba položky
     */
    private function __construct(
        public string $itemId,
        public int $expectedVersion,
        public ?string $vatCode = null,
        public ?string $approvedMessage = null,
    ) {}

    /** Přímé potvrzení: zařízení podepisuje obsah akce, sazba zůstane, jakou položka má. */
    public static function direct(string $itemId, int $expectedVersion): self
    {
        return new self($itemId, $expectedVersion);
    }

    /**
     * Potvrzení ze schváleného návrhu: vstup i podepsaná zpráva jsou z téhož návrhu, takže souhlas
     * nejde přenést na jinou položku ani sazbu; zvenku zprávu souhlasu předat nejde. Vstup ověřil
     * modul příkazu při vzniku návrhu.
     */
    public static function fromApproved(ApprovedCommand $command): self
    {
        /** @var array{item_id: string, expected_version: int, vat_code: string|null} $input */
        $input = $command->input;

        return new self($input['item_id'], $input['expected_version'], $input['vat_code'], $command->signedMessage());
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $item = PriceListItem::lockForChange($context, $this->itemId, $this->expectedVersion);
        $vatCode = $this->approvedMessage === null ? $item->vat_code : $this->vatCode;
        $item->assertConfirmable($vatCode);

        $item->vat_code = $vatCode;
        $item->state = PriceListItemState::Confirmed;
        $item->save();
        $context->record(PriceListItemConfirmed::class, $item->id, ['unit_price' => $item->unit_price, 'vat_code' => $vatCode]);
        AggregateVersion::advance($item, $item->version);

        return ['item_id' => $item->id, 'version' => $item->version];
    }

    public function signedMessage(Actor $actor): string
    {
        return $this->approvedMessage ?? CanonicalJson::encode([
            'action' => 'confirm_price_list_item',
            'company_id' => strtolower($actor->companyId ?? ''),
            'item_id' => strtolower($this->itemId),
            'expected_version' => $this->expectedVersion,
        ]);
    }
}
