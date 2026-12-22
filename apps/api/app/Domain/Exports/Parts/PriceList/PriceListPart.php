<?php

namespace App\Domain\Exports\Parts\PriceList;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\PriceList\PriceListRecordKind;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\Parts\ExportPart;
use App\Domain\Exports\Parts\RecordsFile;
use App\Domain\PriceList\PriceListItem;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\Collection;

/**
 * Položky ceníku, i nepotvrzené a vyřazené (#1621), `price_list.json`. Cena je v haléřích za jednotku; jestli je bez DPH
 * (`net`), nebo s ním (`gross`), má plátce jedno na celý ceník, u neplátce je `price_basis` prázdný.
 */
final readonly class PriceListPart implements ExportPart
{
    public function name(): string
    {
        return 'price_list';
    }

    public function title(): string
    {
        return 'Ceník';
    }

    public function write(Actor $system, ExportArchive $archive): void
    {
        $archive->addText('price_list.json', (new RecordsFile($system))->add(
            fn () => PriceListItem::query(),
            function (Collection $items, Timezone $timezone): array {
                $company = Company::current();
                $basis = $company->vat_payer ? $company->price_basis : null;

                return array_values($items->map(fn (PriceListItem $item) => [
                    'address' => RecordsFile::address(PriceListRecordKind::NAME, $item->id),
                    'name' => $item->name,
                    'unit' => $item->unit->value,
                    'unit_price' => $item->unit_price,
                    'currency' => $item->currency,
                    'price_basis' => $basis,
                    'vat_code' => $item->vat_code,
                    'state' => $item->state->value,
                    'origin' => $item->origin->value,
                    'created_at' => RecordsFile::instant($item->created_at, $timezone),
                ])->all());
            },
        )->json());
    }
}
