<?php

namespace App\Domain\Proposals\Commands\ConfirmPriceListItems;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\PriceList\Actions\ConfirmPriceListItems;
use App\Domain\PriceList\Photos\PhotoPrices;
use App\Domain\PriceList\Photos\PricePhotoReader;
use App\Domain\PriceList\PriceListItem;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\ConfirmPriceListItem\ConfirmPriceListItemCommand;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\SubjectRef;
use Illuminate\Support\Str;

/**
 * Karta „Uložit do ceníku tyhle položky z fotky?“ (#63): seznam všech položek z jedné fotky a jeden podpis (zakladatel
 * 22. 12. 2026: „Jedna karta, jeden podpis (Doporučeno)“). Vstup je fotka (podle ní novější karta nahradí čekající)
 * a položky ve tvaru vstupu `confirm_price_list_item`; každou ověří {@see ConfirmPriceListItemCommand} stejně jako
 * samostatnou kartu. `said` říká, podle čeho jsou ceny přepočtené z dokladu: další údaj od řemeslníka se k tomu přidá
 * a na potvrzení nemá vliv. Text je věta a seznam v Markdownu, jaký aplikace u věty Báry umí.
 */
final readonly class ConfirmPriceListItemsCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'confirm_price_list_items';

    public function __construct(private Actions $actions, private ConfirmPriceListItemCommand $single) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'uložení položek z fotky do ceníku';
    }

    /** „Uložit do ceníku tyhle položky z fotky?“ a na řádek „- Kotvení lišt za 40,50 Kč/m bez DPH, DPH 21 %“. */
    public function text(array $input): ?string
    {
        try {
            $entries = self::entries($input);
        } catch (Rejection) {
            return null;
        }
        $items = PriceListItem::query()->whereKey(array_column($entries, 'item_id'))->get()->keyBy('id');
        $lines = [];
        foreach ($entries as $entry) {
            $item = $items->get($entry['item_id']);
            $vat = $item === null ? null : ConfirmPriceListItemCommand::spokenVat(data_get($entry, 'vat_code'));
            if ($item === null || $vat === null) {
                return null;
            }
            $lines[] = '- '.Str::squish($item->name)." za {$item->spokenUnitPrice()}{$vat}";
        }

        return (count($lines) === 1 ? 'Uložit do ceníku tuhle položku z fotky?' : 'Uložit do ceníku tyhle položky z fotky?')."\n".implode("\n", $lines);
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['photo_id', 'items', 'said'], [], 'invalid_payload');
        PayloadFields::id($input, 'photo_id', 'invalid_payload');
        $said = $input['said'];
        if (! is_array($said) || array_filter($said, fn (mixed $value): bool => $value !== null && ! is_string($value)) !== []) {
            throw new Rejection('invalid_payload', 'Údaje o cenách na dokladu jsou kódy, nebo nic.');
        }
        /** @var array<string, string|null> $said */
        PayloadFields::only($said, [PhotoPrices::BASIS, PhotoPrices::RATE], [], 'invalid_payload');
        $entries = self::entries($input);
        if (count(array_unique(array_column($entries, 'item_id'))) !== count($entries)) {
            throw new Rejection('invalid_payload', 'Položka je na kartě dvakrát.');
        }
        foreach ($entries as $entry) {
            $this->single->validate($entry, $subject);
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
        return $this->actions->run($actor, ConfirmPriceListItems::fromApproved($command), $command->idempotencyKey, $command->signature);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return non-empty-list<array<string, mixed>&array{item_id: string}>
     *
     * @throws Rejection `invalid_payload`
     */
    private static function entries(array $input): array
    {
        $items = $input['items'] ?? null;
        if (! is_array($items) || ! array_is_list($items) || $items === [] || count($items) > PricePhotoReader::MAX_LINES) {
            throw new Rejection('invalid_payload', 'Karta potřebuje jednu až '.PricePhotoReader::MAX_LINES.' položek.');
        }
        $entries = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                throw new Rejection('invalid_payload', 'Položka karty není objekt.');
            }
            /** @var array<string, mixed> $item */
            $entries[] = ['item_id' => (string) PayloadFields::id($item, 'item_id', 'invalid_payload')] + $item;
        }

        return $entries;
    }
}
