<?php

namespace App\Domain\Exports\Parts\Notebook;

use App\Domain\Actions\Actor;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\Parts\ExportPart;
use App\Domain\Exports\Parts\RecordsFile;
use App\Domain\Notebook\NotebookEntry;
use App\Domain\People\Person;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\Collection;

/** Zápisník ve všech stavech (#1622). Lidi načte jednou za dávku, z jejich záznamů stačí ID. */
final readonly class NotebookPart implements ExportPart
{
    public function name(): string
    {
        return 'notebook';
    }

    public function title(): string
    {
        return 'Zápisník';
    }

    public function write(Actor $system, ExportArchive $archive): void
    {
        $archive->addText('notebook.json', (new RecordsFile($system))->add(
            fn () => NotebookEntry::query()->with('people:id'),
            fn (Collection $entries, Timezone $timezone): array => array_values($entries->map(fn (NotebookEntry $entry) => [
                'address' => RecordsFile::address('notebook', $entry->id),
                'list' => $entry->list,
                'text' => $entry->text,
                'quantity' => $entry->quantity === null ? null : (float) $entry->quantity,
                'unit' => $entry->unit?->value,
                'state' => $entry->state,
                'origin' => $entry->origin,
                'job' => RecordsFile::address('jobs', $entry->job_id),
                'people' => $entry->people->map(fn (Person $person) => RecordsFile::address('people', $person->id))->sort()->values()->all(),
                'remind_at' => RecordsFile::instant($entry->remind_at, $timezone),
                'recurrence' => $entry->recurrence,
                'created_at' => RecordsFile::instant($entry->created_at, $timezone),
            ])->all()),
        )->chunks());
    }
}
