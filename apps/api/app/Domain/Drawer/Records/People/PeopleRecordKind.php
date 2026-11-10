<?php

namespace App\Domain\Drawer\Records\People;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\Mention;
use App\Domain\Drawer\Records\NothingToExclude;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatusPolicy;
use App\Domain\People\Names\NameCase;
use App\Domain\People\Person;
use App\Domain\People\PersonSearch;
use App\Domain\People\Roles\PersonRole;
use App\Domain\People\Roles\RoleAssignment;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Druh záznamu `people` (#862): lidé, se kterými řemeslník pracovně jedná. Hledá se podle jména
 * a krátkého jména přes {@see PersonSearch::among()}; filtruje se podle role a podle toho, jestli
 * je zákazník, nebo patří mezi ostatní (#288). Aplikace je vypisuje abecedně (návrh 11a).
 *
 * TODO(#596): člen bez role vlastníka zatím hledá a čte lidi jako vlastník; omezení na lidi
 * z přiřazených zakázek přijde s rolemi.
 *
 * @implements RecordKind<Person>
 */
final readonly class PeopleRecordKind implements NothingToExclude, RecordKind
{
    public const string NAME = 'people';

    /** Kolik nejnovějších zakázek nese čtení člověka; další jdou vypsat druhem zakázek podle `person_id`. */
    public const int JOBS = RecordQuery::DEFAULT_LIMIT;

    private const string ROLE = 'role';

    /** Filtr přepínače přihrádky Lidé (návrh 11a, vize 5.7): zákazníci, nebo všichni ostatní. */
    public const string GROUP = 'group';

    /** Zákazník: má roli zákazníka; může mít i další. */
    public const string CUSTOMERS = 'customers';

    /** Ostatní: všichni, kdo roli zákazníka nemají (prodejna, kolega, účetní, člověk bez role). */
    public const string OTHERS = 'others';

    private const string ORDER = 'order';

    private const string ALPHABETICAL = 'alphabetical';

    /**
     * Klíč abecedního výpisu: příjmení v českém řazení (Č po C, Ch po H), jak ho podle jména dodal
     * model; než ho dodá, celé jméno. Člověk bez jména je na konci ({@see RecordQuery::page()}).
     */
    private const string ALPHABETICAL_KEY = 'coalesce(persons.short_name, persons.display_name) collate "cs-CZ-x-icu"';

    public function __construct(private PersonSearch $people, private JobStatusPolicy $policy) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function section(): string
    {
        return 'people';
    }

    public function filters(): FilterSchema
    {
        return new FilterSchema([
            self::ROLE => FilterSchema::oneOf(array_column(PersonRole::cases(), 'value'), 'V jakém vztahu člověk k řemeslníkovi je: customer zákazník, shop obchod, colleague kolega, accountant účetní, helper pomocník.'),
            self::GROUP => FilterSchema::oneOf([self::CUSTOMERS, self::OTHERS], 'Zákazníci, nebo ostatní: customers má roli zákazníka, others ji nemá.'),
            self::ORDER => FilterSchema::oneOf([self::ALPHABETICAL], 'alphabetical řadí výpis abecedně podle příjmení místo podle data; sort se k němu neposílá.'),
        ]);
    }

    public function source(Actor $actor): Builder
    {
        return Person::query()->with(['identifiers', 'roles']);
    }

    public function search(Builder $records, TextQuery $text, RecordQuery $query): RecordPage
    {
        $timezone = Company::current()->timezone;
        $found = $this->filtered($this->people->among($records, $text->text), $query);

        return $query->top($found, fn (Person $person) => $this->row($person, $timezone));
    }

    /**
     * Od nejnovějšího, nebo abecedně (`order`); abecední pořadí je pevné, směr si k němu dotaz říct nesmí.
     *
     * @throws Rejection abecední výpis se směrem, nebo kurzor není z předchozí stránky tohoto dotazu
     */
    public function list(Builder $records, RecordQuery $query): RecordPage
    {
        $timezone = Company::current()->timezone;
        $row = fn (Person $person) => $this->row($person, $timezone);
        $filtered = $this->filtered($records, $query);

        if ($query->filter(self::ORDER) !== self::ALPHABETICAL) {
            return $query->page($filtered, $row);
        }
        if ($query->directionChosen) {
            throw new Rejection(
                'invalid_record_filter',
                'Abecední výpis lidí (order alphabetical) má pevné pořadí podle příjmení, sort k němu nepatří, nic se nenačetlo. Pošli jen jedno z nich.',
                ['kind' => self::NAME, 'fields' => [self::ORDER]],
            );
        }

        return $query->ascending()->page($filtered, $row, 'sort_name', self::ALPHABETICAL_KEY);
    }

    public function read(Builder $records, RecordAddress $address, Actor $actor): ?array
    {
        $person = $records->find($address->id);

        if ($person === null) {
            return null;
        }
        // TODO(#297): zakázky vložené do čtení člověka míjejí `excluded()` druhu zakázek; až zakázka
        // začne něco vyřazovat (omezení zpracování, role z #596), musí to platit i tady.
        $jobs = Job::query()->where('customer_person_id', $person->id);
        $timezone = Company::current()->timezone;

        return [
            'address' => $address->toString(),
            'name' => $person->display_name,
            'short_name' => $person->short_name,
            'initial' => $person->initial,
            'name_forms' => $person->name_forms,
            'identifier' => $person->shownIdentifier(),
            'kind' => $person->kind->value,
            'roles' => array_values($person->roles->map(fn (RoleAssignment $role) => $role->role->value)->all()),
            'identifiers' => $person->shownIdentifiers(),
            'unverified_contacts' => $person->shownUnverifiedContacts(),
            'created_at' => $person->created_at === null ? null : IsoTimeRange::instantIn($person->created_at, $timezone),
            'jobs_count' => (clone $jobs)->count(),
            'jobs' => array_values($jobs->orderByDesc('created_at')->orderByDesc('id')->limit(self::JOBS)->get()->map(fn (Job $job) => [
                'address' => (new RecordAddress(JobsRecordKind::NAME, $job->id))->toString(),
                'title' => $job->title,
                'status' => $job->status->value,
                'state' => $this->policy->isTerminal($job->status) ? JobsRecordKind::CLOSED : JobsRecordKind::OPEN,
                'job_site_address' => $job->job_site_address,
            ])->all()),
        ];
    }

    public function rowOf(Model $record): RecordRow
    {
        return $this->row($record, Company::current()->timezone);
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
        return 'Omezení zpracování u člověka v datech zatím není (#297) a lidé nenesou finance; do rolí (#596) je člen vidí jako vlastník.';
    }

    /**
     * @param  Builder<Person>  $records
     * @return Builder<Person>
     */
    private function filtered(Builder $records, RecordQuery $query): Builder
    {
        $role = $query->filter(self::ROLE);
        $customer = fn (Builder $roles) => $roles->where('role', PersonRole::Customer->value);

        if ($role !== null) {
            $records->whereHas('roles', fn (Builder $roles) => $roles->where('role', $role));
        }

        return match ($query->filter(self::GROUP)) {
            self::CUSTOMERS => $records->whereHas('roles', $customer),
            self::OTHERS => $records->whereDoesntHave('roles', $customer),
            default => $records,
        };
    }

    /**
     * Člověka beze jména ukáže identifikátor; u člověka se jménem identifikátor rozliší dva stejně
     * pojmenované. Do věty jde krátké jméno v pádě, který Bára uvede; člověk bez tvarů od modelu
     * (#458) dosadí v každém pádě to, čím se ukazuje, a člověk bez jména i kontaktu
     * {@see self::unnamed()}, ne popisek řádku. Kde by krátké jméno dva lidi nerozlišilo, dosadí
     * se to, čím se člověk ukazuje ({@see Mention::full()}).
     */
    private function row(Person $person, Timezone $timezone): RecordRow
    {
        $shown = $person->shownName();

        return new RecordRow(
            new RecordAddress(self::NAME, $person->id),
            $shown ?? 'Člověk bez jména a kontaktu',
            $shown === null ? self::unnamed() : new Mention($person->short_name ?? $shown, $person->name_forms ?? [], $shown),
            $person->display_name === null ? null : $person->shownIdentifier(),
            $person->created_at?->toImmutable()->setTimezone($timezone->name),
            initial: $person->initial,
        );
    }

    /** Jak Bára ve větě řekne člověka, o kterém neví jméno ani kontakt. */
    private static function unnamed(): Mention
    {
        return new Mention('člověk bez jména', [
            NameCase::Genitive->value => 'člověka bez jména',
            NameCase::Dative->value => 'člověku bez jména',
            NameCase::Accusative->value => 'člověka bez jména',
            NameCase::Instrumental->value => 'člověkem bez jména',
        ]);
    }
}
