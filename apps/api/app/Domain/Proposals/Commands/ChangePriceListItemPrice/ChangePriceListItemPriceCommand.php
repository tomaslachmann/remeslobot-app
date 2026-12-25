<?php

namespace App\Domain\Proposals\Commands\ChangePriceListItemPrice;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\PriceList\Actions\ChangePriceListItemPrice;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\PayloadForModel;
use Illuminate\Support\Str;

/**
 * Návrh „Změň ceník“ (#107): řečená cena se tiše nepřepisuje, změnu řemeslník potvrdí podpisem.
 * Vstup je položka, verze, na kterou se návrh ptal (položka změněná mezitím skončí konfliktem
 * verze), nová cena a původ. Návrh, který by nešel provést, nevznikne. Položka patří firmě, ne
 * subjektu návrhu, proto subjekt neřeší. Text karty skládá ze vstupu ({@see ComposesText}).
 *
 * Návrh zakládá hotový blok položky ceníku z diktátu, když řemeslník na otázku k řečené ceně
 * odpověděl „změnit ceník“ (návrh §3.4, #1162); rozdíl ceny sám návrh nezaloží.
 */
final readonly class ChangePriceListItemPriceCommand implements ComposesText, LabelsKind, PayloadForModel
{
    public const string NAME = 'change_price_list_item_price';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'změnu ceny v ceníku';
    }

    /** „Změnit v ceníku „Pokládka vinylu“ z 350 Kč na 380 Kč za m²?“: věc, cena a jednotka položky ze vstupu. */
    public function text(array $input): ?string
    {
        $id = $input['item_id'] ?? null;
        $item = is_string($id) && Str::isUuid($id) ? PriceListItem::query()->find($id) : null;
        $price = $input['unit_price'] ?? null;

        if ($item === null || ! is_int($price)) {
            return null;
        }

        return sprintf('Změnit v ceníku „%s“ z %s na %s za %s?', $item->name, SpokenAmount::of($item->unit_price, $item->currency), SpokenAmount::of($price, $item->currency), $item->unit->label());
    }

    /** Nová cena v korunách. */
    public function payloadForModel(array $payload): array
    {
        return SpokenAmount::fields($payload, ['unit_price']);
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
