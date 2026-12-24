<?php

namespace App\Domain\Drawer\Records\Papers;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\Jobs\JobFilter;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\KeptFromReading;
use App\Domain\Drawer\Records\NothingToExclude;
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\Papers\Paper;
use App\Domain\Papers\Papers;
use App\Domain\People\PersonSearch;
use App\Support\Time\IsoTimeRange;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Druh záznamu `papers` (#2286, CONTEXT: Dokument): písemnosti firmy, aby Bára věděla, co už komu napsala, a dřívější
 * dokument vzala jako vzor („udělej smlouvu jako u Nováka“). Hledá se v názvu dokumentu, názvu zakázky a jménu zákazníka;
 * filtruje se podle člověka (i dokumenty jeho zakázek), zakázky a dne vzniku. Zahozené dokumenty se nečtou.
 *
 * Detail nese poslední verzi: bloky i s jejich `id`, která opíše úprava (`draft_paper`), a stav ({@see Paper::state()}).
 * Částky v dokumentu jsou slova, ne účetní údaj, proto druh nemá míry ani značku peněz.
 *
 * Podepsaný dokument, který po výmazu zákazníka zůstal jako důkaz, se Báře nenabízí ani nečte ({@see KeptFromReading},
 * #297), takže ho nevezme ani za vzor; řemeslník ho má v aplikaci dál.
 *
 * TODO(#1516): hledání řadí od nejnovějšího, ne podle shody (stejně jako u nabídek).
 *
 * @implements KeptFromReading<Paper>
 * @implements RecordKind<Paper>
 */
final readonly class PapersRecordKind implements KeptFromReading, NothingToExclude, RecordKind
{
    public const string NAME = Papers::RECORD_KIND;

    public function name(): string
    {
        return self::NAME;
    }

    public function section(): string
    {
        return 'documents';
    }

    /** TODO(#746): změna textu pro model bez evalu. */
    public function filters(): FilterSchema
    {
        return new FilterSchema([
            FilterSchema::PERSON => FilterSchema::reference('Člověk, jehož dokumenty (smlouva, záruční list, dopis) chceš; i ty u jeho zakázek.'),
            FilterSchema::JOB => FilterSchema::reference('Zakázka, jejíž dokumenty chceš.'),
            ...FilterSchema::period('Den vzniku dokumentu'),
        ]);
    }

    public function source(Actor $actor): Builder
    {
        return Papers::kept()->with(['person.identifiers', 'job.customer.identifiers']);
    }

    public function search(Builder $records, TextQuery $text, RecordQuery $query): RecordPage
    {
        $byText = $text->apply(Paper::query(), ['title'], ['person' => PersonSearch::COLUMNS, 'job' => ['title']])->select('id');
        $records->where(fn (Builder $found) => $found->whereIn('id', $byText)
            ->orWhere(fn (Builder $ofCustomer) => JobFilter::ofCustomerMatching($ofCustomer, $text)));

        return $query->top($this->filtered($records, $query)->orderByDesc('created_at')->orderByDesc('id'), fn (Paper $paper) => $this->row($paper));
    }

    public function list(Builder $records, RecordQuery $query): RecordPage
    {
        return $query->page($this->filtered($records, $query), fn (Paper $paper) => $this->row($paper));
    }

    public function read(Builder $records, RecordAddress $address, Actor $actor): ?array
    {
        $paper = $records->find($address->id);
        if (! $paper instanceof Paper) {
            return null;
        }
        $version = $paper->latestVersion();
        $customer = $paper->customer();
        $timezone = Company::current()->timezone;

        return [
            'address' => $address->toString(),
            'title' => $version->title,
            'state' => $paper->state(),
            'job' => $paper->job_id === null ? null : (new RecordAddress(JobsRecordKind::NAME, $paper->job_id))->toString(),
            'job_title' => $paper->job?->title,
            'customer' => $customer === null ? null : (new RecordAddress(PeopleRecordKind::NAME, $customer->id))->toString(),
            'customer_name' => $customer?->shownName(),
            'version' => $version->number,
            'created_at' => IsoTimeRange::instantIn($paper->created_at, $timezone),
            'changed_at' => IsoTimeRange::instantIn($version->created_at, $timezone),
            'signers' => $version->signers,
            'blocks' => $version->content,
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

    /** Bez dokumentů vymazaných zákazníků; dokument číslo nemá, takže text hledání nic nevrátí. */
    public function offered(Builder $records, ?TextQuery $named): Builder
    {
        return Papers::withoutErased($records);
    }

    public function excluded(Builder $query, Actor $actor): Builder
    {
        return $query;
    }

    public function nothingToExcludeBecause(): string
    {
        return 'Dokument je písemnost firmy pro zákazníka a každý uživatel firmy je vlastník; zákazník šuplík nečte, zahozené dokumenty vynechá už zdroj a firmu drží BelongsToCompany i RLS.';
    }

    /**
     * @param  Builder<Paper>  $records
     * @return Builder<Paper>
     */
    private function filtered(Builder $records, RecordQuery $query): Builder
    {
        $person = $query->personId();
        if ($person !== null) {
            Papers::belongingTo($records, $person);
        }
        [$from, $until] = $query->period(Company::current()->timezone);
        if ($from !== null) {
            $records->where('created_at', '>=', $from);
        }
        if ($until !== null) {
            $records->where('created_at', '<', $until);
        }

        return JobFilter::ofJob($records, $query);
    }

    /** Titulek je název dokumentu, pod ním zákazník a zakázka. Vlastní detail dokument nemá: je v detailu zakázky, jinak člověka. */
    private function row(Paper $paper): RecordRow
    {
        return new RecordRow(
            new RecordAddress(self::NAME, $paper->id),
            $paper->title,
            implode(' · ', array_filter([$paper->customer()?->shownName(), $paper->job?->title], is_string(...))) ?: null,
            $paper->created_at->setTimezone(Company::current()->timezone->name),
            $paper->state(),
            // Dokument má právě jedno z `job_id` a `person_id` (`papers_owner_check`).
            home: ($paper->job_id === null ? new RecordAddress(PeopleRecordKind::NAME, (string) $paper->person_id) : new RecordAddress(JobsRecordKind::NAME, $paper->job_id))->toString(),
        );
    }
}
