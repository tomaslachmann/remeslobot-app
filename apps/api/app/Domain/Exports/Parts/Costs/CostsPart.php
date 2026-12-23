<?php

namespace App\Domain\Exports\Parts\Costs;

use App\Domain\Actions\Actor;
use App\Domain\Costs\Cost;
use App\Domain\Costs\Receipts\Lines\ReceiptLines;
use App\Domain\Drawer\Records\Costs\CostsRecordKind;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\Parts\ExportPart;
use App\Domain\Exports\Parts\Files\FilesPart;
use App\Domain\Exports\Parts\RecordsFile;
use App\Support\Time\DatabaseTime;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\Collection;

/**
 * Náklady firmy s přečtenými položkami účtenky (#1621), `costs.json`. Částky jsou celá čísla v nejmenší jednotce měny
 * nákladu (haléře, centy), nejasný údaj je prázdný a vyjmenovaný v `unclear_fields`. Zrušený náklad tu je taky, pozná se
 * podle `cancelled_at`. `file_id` je ID fotky účtenky; kde je v archivu, říká `files.json` ({@see FilesPart}).
 *
 * @phpstan-import-type StoredLine from ReceiptLines
 */
final readonly class CostsPart implements ExportPart
{
    public function name(): string
    {
        return 'costs';
    }

    public function title(): string
    {
        return 'Náklady';
    }

    public function write(Actor $system, ExportArchive $archive): void
    {
        $archive->addText('costs.json', (new RecordsFile($system))->add(
            fn () => Cost::query(),
            function (Collection $costs, Timezone $timezone): array {
                $lines = ReceiptLines::ofCosts(array_values($costs->map(fn (Cost $cost) => $cost->id)->all()));

                return array_values($costs->map(fn (Cost $cost) => self::record($cost, $lines[$cost->id] ?? [], $timezone))->all());
            },
        )->json());
    }

    /**
     * @param  list<StoredLine>  $lines
     * @return array<string, mixed>
     */
    private static function record(Cost $cost, array $lines, Timezone $timezone): array
    {
        return [
            'address' => RecordsFile::address(CostsRecordKind::NAME, $cost->id),
            'description' => $cost->description,
            'supplier' => $cost->supplier,
            'purchased_on' => $cost->purchased_on,
            'total' => $cost->total,
            'vat_amount' => $cost->vat_amount,
            'currency' => $cost->currency,
            'job' => RecordsFile::address(JobsRecordKind::NAME, $cost->job_id),
            'cost_only' => $cost->cost_only,
            'origin' => $cost->origin->value,
            'file_id' => $cost->file_id,
            'unclear_fields' => $cost->unclear_fields,
            'receipt_lines' => array_map(fn (array $line) => [
                'position' => $line['position'],
                'name' => $line['name'],
                'quantity' => $line['quantity'],
                'unit' => $line['unit'],
                'unit_price' => $line['unit_price'],
                'total' => $line['total'],
                'unclear_fields' => $line['unclear'],
            ], $lines),
            'created_at' => RecordsFile::instant($cost->created_at, $timezone),
            'cancelled_at' => RecordsFile::instant(DatabaseTime::parse($cost->cancelled_at), $timezone),
        ];
    }
}
