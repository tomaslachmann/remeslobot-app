<?php

namespace App\Domain\Drawer\Records\Notebook;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\NothingToExclude;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\Notebook\NotebookEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Druh záznamu `notebook` (#299): záznamy Zápisníku (CONTEXT: Zápisník), ať Bára přečte „co mám na nákup
 * k Novákové“. Hledá se v textu a názvu seznamu; filtruje se podle seznamu, stavu a zakázky. Zrušené záznamy vrátí
 * jen filtr stavu `cancelled`. Řádek nese stav a pod textem seznam, množství a zakázku.
 *
 * @implements RecordKind<NotebookEntry>
 */
final readonly class NotebookRecordKind implements NothingToExclude, RecordKind
{
    public const string NAME = 'notebook';

    private const string LIST = 'list';

    private const string STATE = 'state';

    public function name(): string
    {
        return self::NAME;
    }

    public function section(): string
    {
        return 'notebook';
    }

    public function filters(): FilterSchema
    {
        return new FilterSchema([
            self::LIST => ['type' => 'string', 'maxLength' => AddNotebookEntry::LIST_LIMIT, 'description' => 'Název seznamu, jak je u záznamů (třeba Nákup); na velikosti písmen nezáleží.'],
            self::STATE => FilterSchema::oneOf(NotebookEntry::STATES, 'open otevřené, done hotové (odškrtnuté), cancelled zrušené. Bez filtru přijdou otevřené i hotové, zrušené ne.'),
            FilterSchema::JOB => FilterSchema::reference('Zakázka, ke které záznamy patří.'),
        ]);
    }

    public function source(Actor $actor): Builder
    {
        return NotebookEntry::query()->with('job');
    }

    public function search(Builder $records, TextQuery $text, RecordQuery $query): RecordPage
    {
        $found = $this->filtered($text->apply($records, ['text', 'list']), $query)->orderByDesc('created_at')->orderByDesc('id');

        return $query->top($found, fn (NotebookEntry $entry) => $this->row($entry));
    }

    public function list(Builder $records, RecordQuery $query): RecordPage
    {
        return $query->page($this->filtered($records, $query), fn (NotebookEntry $entry) => $this->row($entry));
    }

    public function read(Builder $records, RecordAddress $address, Actor $actor): ?array
    {
        $entry = $records->find($address->id);

        if (! $entry instanceof NotebookEntry) {
            return null;
        }

        return [
            'address' => $address->toString(),
            ...$entry->described(),
            'job' => $entry->job_id === null ? null : (new RecordAddress(JobsRecordKind::NAME, $entry->job_id))->toString(),
            'job_title' => $entry->job?->title,
        ];
    }

    public function rowOf(Model $record): RecordRow
    {
        return $this->row($record);
    }

    public function measures(): array
    {
        return [];
    }

    public function excluded(Builder $query, Actor $actor): Builder
    {
        return $query;
    }

    public function nothingToExcludeBecause(): string
    {
        return 'Zápisník jsou věci řemeslníka a každý uživatel firmy je vlastník; zákazník ho přes čtecí nástroje nedostane (režimy nástrojů) a firmu drží BelongsToCompany i RLS.';
    }

    /**
     * @param  Builder<NotebookEntry>  $records
     * @return Builder<NotebookEntry>
     */
    private function filtered(Builder $records, RecordQuery $query): Builder
    {
        $state = $query->filter(self::STATE);
        $state === null ? $records->where('state', '!=', NotebookEntry::CANCELLED) : $records->where('state', $state);
        $list = $query->filter(self::LIST);
        if (is_string($list)) {
            // Stejně jako zápis (AddNotebookEntry): seznam se porovnává bez ohledu na velikost písmen, bez další normalizace.
            NotebookEntry::inList($records, $list);
        }
        if ($query->filter(FilterSchema::JOB) !== null) {
            $records->where('job_id', $query->filter(FilterSchema::JOB));
        }

        return $records;
    }

    /** Titulek je text záznamu, pod ním seznam, množství a zakázka. */
    private function row(NotebookEntry $entry): RecordRow
    {
        return new RecordRow(
            new RecordAddress(self::NAME, $entry->id),
            $entry->text,
            implode(' · ', array_filter([$entry->list, $entry->amount(), $entry->job?->title], fn (?string $part) => $part !== null && $part !== '')),
            $entry->created_at->setTimezone(Company::current()->timezone->name),
            $entry->state,
            origin: $entry->origin,
        );
    }
}
