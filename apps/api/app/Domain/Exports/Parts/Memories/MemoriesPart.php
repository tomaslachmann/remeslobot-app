<?php

namespace App\Domain\Exports\Parts\Memories;

use App\Domain\Actions\Actor;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\Memories\MemoriesRecordKind;
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\Parts\ExportPart;
use App\Domain\Exports\Parts\RecordsFile;
use App\Domain\Memories\HeldMemories;
use App\Domain\Memories\Memory;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\Collection;

/**
 * Co si Bára pamatuje (#1621), `memories.json`. Čí paměť v archivu smí být, říká {@see HeldMemories::forExport()}.
 *
 * Co Bára už nedrží (`forgotten_at`), je jen kostra bez textu (ADR 0040), i starší znění, které nahradila oprava a které
 * text v databázi ještě má: řemeslníkovi se neukáže nikde jinde, takže ani tady. Text vyprázdní už dotaz, část ho jen čte.
 */
final readonly class MemoriesPart implements ExportPart
{
    public function name(): string
    {
        return 'memories';
    }

    public function title(): string
    {
        return 'Paměť';
    }

    public function write(Actor $system, ExportArchive $archive): void
    {
        $archive->addText('memories.json', (new RecordsFile($system))->add(
            fn () => HeldMemories::forExport(),
            function (Collection $memories, Timezone $timezone): array {
                $members = TradesmanProfile::accountNames(array_values(array_unique(array_filter($memories->map(fn (Memory $memory) => $memory->user_id)->all(), is_string(...)))));

                return array_values($memories->map(fn (Memory $memory) => [
                    'address' => RecordsFile::address(MemoriesRecordKind::NAME, $memory->id),
                    'kind' => $memory->kind->value,
                    'text' => $memory->text,
                    'subject' => $memory->subject_type->value,
                    'person' => RecordsFile::address(PeopleRecordKind::NAME, $memory->person_id),
                    'job' => RecordsFile::address(JobsRecordKind::NAME, $memory->job_id),
                    'member' => $members[(string) $memory->user_id] ?? null,
                    'origin' => $memory->origin->value,
                    'about_money' => $memory->about_money,
                    'remembered_at' => RecordsFile::instant($memory->created_at, $timezone),
                    'valid_until' => RecordsFile::instant($memory->valid_until, $timezone),
                    'forgotten_at' => RecordsFile::instant($memory->forgotten_at, $timezone),
                    'replaces' => RecordsFile::address(MemoriesRecordKind::NAME, $memory->supersedes_id),
                ])->all());
            },
        )->json());
    }
}
