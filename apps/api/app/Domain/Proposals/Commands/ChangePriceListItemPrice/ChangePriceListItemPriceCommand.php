<?php

namespace App\Domain\Proposals\Commands\ChangePriceListItemPrice;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateLookup;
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
 * verze), nová cena a původ. Položka patří firmě, ne subjektu návrhu, proto subjekt neřeší.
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
        PayloadFields::count($input, 'expected_version', 'invalid_payload');
        PriceListItem::assertPrice(PayloadFields::count($input, 'unit_price', 'invalid_payload'));
        PayloadFields::oneOf($input, 'origin', array_column(PriceListItemOrigin::cases(), 'value'), 'invalid_payload');

        if (! AggregateLookup::exists(PriceListItem::class, $itemId)) {
            throw new Rejection('invalid_payload', 'Položka ceníku neexistuje.');
        }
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
        /** @var array{item_id: string, expected_version: int, unit_price: int, origin: string} $input */
        $input = $command->input;

        return $this->actions->run($actor, new ChangePriceListItemPrice(
            $input['item_id'],
            $input['expected_version'],
            $input['unit_price'],
            PriceListItemOrigin::from($input['origin']),
            $command->signedMessage(),
        ), $command->idempotencyKey, $command->signature);
    }
}
