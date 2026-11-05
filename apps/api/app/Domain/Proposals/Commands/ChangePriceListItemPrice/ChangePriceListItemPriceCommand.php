<?php

namespace App\Domain\Proposals\Commands\ChangePriceListItemPrice;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\PriceList\Actions\ChangePriceListItemPrice;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Návrh „Změň ceník“ (#107): řečená cena se tiše nepřepisuje, změnu řemeslník potvrdí podpisem.
 * Vstup je položka, verze, na kterou se návrh ptal (položka změněná mezitím skončí konfliktem
 * verze), nová cena a původ. Návrh, který by nešel provést, nevznikne. Položka patří firmě, ne
 * subjektu návrhu, proto subjekt neřeší.
 *
 * TODO(#269): návrh zatím nikdo nezakládá; založí ho odpověď „změň ceník“ na otázku k řečené ceně.
 */
final readonly class ChangePriceListItemPriceCommand implements DeferredCommand
{
    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return 'change_price_list_item_price';
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['item_id', 'expected_version', 'unit_price', 'origin'], [], 'invalid_payload');
        $itemId = (string) PayloadFields::id($input, 'item_id', 'invalid_payload');
        $version = PayloadFields::count($input, 'expected_version', 'invalid_payload');
        $unitPrice = PayloadFields::count($input, 'unit_price', 'invalid_payload');
        PayloadFields::oneOf($input, 'origin', array_column(PriceListItemOrigin::cases(), 'value'), 'invalid_payload');

        $item = PriceListItem::query()->find($itemId) ?? throw new Rejection('invalid_payload', 'Položka ceníku neexistuje.');
        if ($item->version !== $version) {
            throw new Rejection('stale_version', 'Položka se mezitím změnila.');
        }
        $item->assertPriceChange($unitPrice);
    }

    public function requiresSignature(): bool
    {
        return true;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        return $this->actions->run($actor, ChangePriceListItemPrice::fromApproved($command), $command->idempotencyKey, $command->signature);
    }
}
