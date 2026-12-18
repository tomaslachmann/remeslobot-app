<?php

namespace App\Domain\Proposals\Commands\RetirePriceListItem;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\PriceList\Actions\RetirePriceListItem;
use App\Domain\PriceList\PriceListItem;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\SubjectRef;
use Illuminate\Support\Str;

/**
 * Návrh „Vyřadit z ceníku?“ (#525, story #524 UC-5): položku řemeslník vyřadí souhlasem s Face ID (zakladatel
 * 25. 11. 2026: „Oprava sama, vyřazení Face ID (Doporučeno)“), protože mění, co slyší zákazník. Vstup je položka
 * a verze, na kterou se návrh ptal (položka změněná mezitím skončí konfliktem verze). Návrh, který by nešel provést
 * (vyřazená položka), nevznikne. Položka patří firmě, ne subjektu návrhu. Text karty skládá ze vstupu.
 */
final readonly class RetirePriceListItemCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'retire_price_list_item';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'vyřazení položky z ceníku';
    }

    /** „Vyřadit z ceníku „Lepení koberců“ za 120 Kč/m²?“: položka a její cena ze vstupu. */
    public function text(array $input): ?string
    {
        $id = $input['item_id'] ?? null;
        $item = is_string($id) && Str::isUuid($id) ? PriceListItem::query()->find($id) : null;

        return $item === null ? null : sprintf('Vyřadit z ceníku „%s“ za %s?', $item->name, $item->spokenUnitPrice());
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['item_id', 'expected_version'], [], 'invalid_payload');
        $itemId = (string) PayloadFields::id($input, 'item_id', 'invalid_payload');
        $version = PayloadFields::count($input, 'expected_version', 'invalid_payload');

        $item = PriceListItem::query()->find($itemId) ?? throw new Rejection('invalid_payload', 'Položka ceníku neexistuje.');
        if ($item->version !== $version) {
            throw new Rejection('stale_version', 'Položka se mezitím změnila.');
        }
        $item->assertNotRetired();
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
        return $this->actions->run($actor, RetirePriceListItem::fromApproved($command), $command->idempotencyKey, $command->signature);
    }
}
