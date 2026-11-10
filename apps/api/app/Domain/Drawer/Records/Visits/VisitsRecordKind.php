<?php

namespace App\Domain\Drawer\Records\Visits;

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Calendar\PastVisits;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\Mention;
use App\Domain\Drawer\Records\NothingToExclude;
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\LocalDate;
use App\Support\Time\SpokenTime;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use WeakMap;

/**
 * Druh záznamu `visits` (#862): proběhlé návštěvy řemeslníka u zákazníka, stejné jako
 * v `list_visits` ({@see PastVisits}). Řádek je celý termín, vícedenní práce dá jeden řádek.
 * Hledá se v zakázce a jménu zákazníka; filtruje se podle zákazníka, zakázky a období.
 *
 * @implements RecordKind<Appointment>
 */
final readonly class VisitsRecordKind implements NothingToExclude, RecordKind
{
    public const string NAME = 'visits';

    /**
     * K jakému okamžiku vznikl dotaz ze {@see source()}: filtry se počítají ke stejnému „teď“
     * ({@see PastVisits::narrow()}), ne k novému.
     *
     * @var WeakMap<Builder<Appointment>, CarbonImmutable>
     */
    private WeakMap $takenAt;

    public function __construct(private PastVisits $visits)
    {
        $this->takenAt = new WeakMap;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function section(): string
    {
        return 'days';
    }

    public function filters(): FilterSchema
    {
        return new FilterSchema([
            FilterSchema::PERSON => FilterSchema::reference('Zákazník, u kterého řemeslník byl.'),
            FilterSchema::JOB => FilterSchema::reference('Zakázka, na které řemeslník byl.'),
            ...FilterSchema::period('Návštěva'),
        ]);
    }

    /** Návštěvy toho, za koho se čte ({@see PastVisits::for()}); kdo za uživatele nejedná, nedostane nic. */
    public function source(Actor $actor): Builder
    {
        $now = CarbonImmutable::now();
        $visits = $this->visits->for($actor, $now);
        $this->takenAt[$visits] = $now;

        return $visits;
    }

    public function search(Builder $records, TextQuery $text, RecordQuery $query): RecordPage
    {
        $timezone = Company::current()->timezone;
        $today = self::today($timezone);
        $found = $this->visits->newestFirst($this->filtered($text->apply($records, PastVisits::textColumns()), $query, $timezone));

        return $query->top($found, fn (Appointment $row) => $this->row($row, $timezone, $today));
    }

    public function list(Builder $records, RecordQuery $query): RecordPage
    {
        $timezone = Company::current()->timezone;
        $today = self::today($timezone);

        return $query->page($this->filtered($records, $query, $timezone), fn (Appointment $row) => $this->row($row, $timezone, $today), 'starts_at', PastVisits::STARTS_AT);
    }

    public function read(Builder $records, RecordAddress $address, Actor $actor): ?array
    {
        $row = $records->find($address->id);

        if ($row === null) {
            return null;
        }
        $timezone = Company::current()->timezone;
        $visit = PastVisits::visit($row);

        return [
            'address' => $address->toString(),
            'kind' => $visit['kind'],
            ...IsoTimeRange::toFieldsIn($visit['during'], $timezone),
            'parts' => array_map(fn (TimeRange $part) => IsoTimeRange::toFieldsIn($part, $timezone), $visit['parts']),
            // TODO(#297): zakázka a zákazník jsou u návštěvy z joinu v {@see PastVisits::all()}
            // (i v řádku výsledku) a míjejí `excluded()` svých druhů; až některý začne něco
            // vyřazovat (omezení zpracování, role z #596), musí to platit i tady.
            'job' => [
                'address' => (new RecordAddress(JobsRecordKind::NAME, $visit['job_id']))->toString(),
                'title' => $visit['job'],
                'job_site_address' => $visit['job_site_address'],
            ],
            'customer' => [
                'address' => (new RecordAddress(PeopleRecordKind::NAME, $visit['customer_person_id']))->toString(),
                'name' => $visit['customer'],
            ],
        ];
    }

    public function rowOf(Model $record): RecordRow
    {
        $timezone = Company::current()->timezone;

        return $this->row($record, $timezone, self::today($timezone));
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
        return 'Návštěva nenese finance ani omezení zpracování; čí návštěvy to jsou, říká už zdroj druhu (jen toho, za koho se čte).';
    }

    /**
     * @param  Builder<Appointment>  $records
     * @return Builder<Appointment>
     */
    private function filtered(Builder $records, RecordQuery $query, Timezone $timezone): Builder
    {
        $reference = fn (string $filter): ?string => is_string($value = $query->filter($filter)) ? $value : null;
        [$from, $until] = $query->period($timezone);

        $takenAt = $this->takenAt[$records] ?? throw new LogicException('Návštěvy jdou filtrovat jen nad dotazem ze source().');

        return $this->visits->narrow($records, $takenAt, $reference(FilterSchema::PERSON), $reference(FilterSchema::JOB), $from, $until);
    }

    /** Dnešek v pásmu firmy, jednou za dotaz: všechny jeho řádky se o roce rozhodnou stejně. */
    private static function today(Timezone $timezone): LocalDate
    {
        return $timezone->localDate(CarbonImmutable::now());
    }

    /** Do věty jde den návštěvy v pásmu firmy; rok jen když není letošní. */
    private function row(Appointment $row, Timezone $timezone, LocalDate $today): RecordRow
    {
        $visit = PastVisits::visit($row);

        return new RecordRow(
            new RecordAddress(self::NAME, $visit['id']),
            $visit['job'],
            new Mention(SpokenTime::numericDate($timezone->localDate($visit['during']->start), $today)),
            implode(', ', array_filter([$visit['customer'], $visit['job_site_address']], is_string(...))) ?: null,
            $visit['during']->start->setTimezone($timezone->name),
        );
    }
}
