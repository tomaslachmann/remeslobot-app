<?php

namespace App\Domain\Proposals\Commands\EditConfirmedPriceListItem;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\PriceList\Actions\EditConfirmedPriceListItem;
use App\Domain\PriceList\PriceListItem;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\ConfirmPriceListItem\ConfirmPriceListItemCommand;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\PayloadForModel;
use App\Domain\Units\Unit;
use Illuminate\Support\Str;

/**
 * Návrh úpravy potvrzené položky ceníku (#525): název, jednotka nebo sazba DPH souhlasem s Face ID (zakladatel
 * 8. 12. 2026: „Nová akce pro změnu názvu, jednotky nebo DPH potvrzené položky, s podpisem jako změna ceny.“). Vstup je
 * celá nová podoba položky, verze, na kterou se návrh ptal, a cena jen se změnou jednotky ({@see EditConfirmedPriceListItem}).
 * Návrh, který by nešel provést nebo nic nemění, nevznikne. Položka patří firmě, ne subjektu návrhu.
 */
final readonly class EditConfirmedPriceListItemCommand implements ComposesText, LabelsKind, PayloadForModel
{
    public const string NAME = 'edit_confirmed_price_list_item';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'úpravu položky v ceníku';
    }

    /**
     * Nová podoba položky s cenou a daní jako u karty „Uložit do ceníku?“: „Změnit v ceníku „Pokládka vinylu“ na 350 Kč/m²
     * bez DPH, DPH 12 %?“, s novým názvem „Změnit v ceníku „Vinyl“ na „Pokládka vinylu“ za 350 Kč/m² bez DPH, DPH 21 %?“.
     */
    public function text(array $input): ?string
    {
        $id = $input['item_id'] ?? null;
        $item = is_string($id) && Str::isUuid($id) ? PriceListItem::query()->find($id) : null;
        $unit = Unit::tryFrom(is_string($input['unit'] ?? null) ? $input['unit'] : '');
        $name = $input['name'] ?? null;
        $vat = $item === null ? null : ConfirmPriceListItemCommand::spokenVat($input['vat_code'] ?? null);
        if ($item === null || $unit === null || ! is_string($name) || $vat === null) {
            return null;
        }
        $price = PriceListItem::spokenPrice(is_int($input['unit_price'] ?? null) ? $input['unit_price'] : $item->unit_price, $item->currency, $unit).$vat;

        return $name === $item->name
            ? sprintf('Změnit v ceníku „%s“ na %s?', $item->name, $price)
            : sprintf('Změnit v ceníku „%s“ na „%s“ za %s?', $item->name, $name, $price);
    }

    /** Cena v korunách; `null` (cena se nemění) zůstane. */
    public function payloadForModel(array $payload): array
    {
        return SpokenAmount::fields($payload, ['unit_price']);
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['item_id', 'expected_version', 'name', 'unit', 'vat_code', 'unit_price'], [], 'invalid_payload');
        $itemId = (string) PayloadFields::id($input, 'item_id', 'invalid_payload');
        $version = PayloadFields::count($input, 'expected_version', 'invalid_payload');
        $name = PayloadFields::text($input, 'name', 'invalid_payload');
        $unit = PayloadFields::text($input, 'unit', 'invalid_payload');
        $vatCode = PayloadFields::nullableText($input, 'vat_code', 'invalid_payload');
        $unitPrice = $input['unit_price'] === null ? null : PayloadFields::count($input, 'unit_price', 'invalid_payload');

        $item = PriceListItem::query()->find($itemId) ?? throw new Rejection('invalid_payload', 'Položka ceníku neexistuje.');
        if ($item->version !== $version) {
            throw new Rejection('stale_version', 'Položka se mezitím změnila.');
        }
        $revision = EditConfirmedPriceListItem::direct($itemId, $version, $name, $unit, $vatCode, $unitPrice)->revisionOf($item)
            ?? throw new Rejection(EditConfirmedPriceListItem::UNCHANGED, 'Tohle položka už má.');
        PriceListItem::assertFree($revision->name, $revision->unit, $item->id);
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
        return $this->actions->run($actor, EditConfirmedPriceListItem::fromApproved($command), $command->idempotencyKey, $command->signature);
    }
}
