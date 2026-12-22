<?php

namespace App\Domain\Drawer\Records\Jobs;

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Calendar\PastVisits;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\Agreements\AgreementsRecordKind;
use App\Domain\Drawer\Records\AppOnly;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\Jobs\Sentences\JobSentences;
use App\Domain\Drawer\Records\NothingToExclude;
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\Drawer\Records\Visits\VisitsRecordKind;
use App\Domain\Jobs\Briefs\EnquiryBrief;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobContact;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\JobStatusPolicy;
use App\Domain\People\PersonSearch;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use WeakMap;

/**
 * Druh záznamu `jobs` (#862): zakázky. Hledá se v názvu, v adrese místa a ve jménu zákazníka
 * (#906); filtruje se podle zákazníka, stavu, toho, jestli je zakázka rozdělaná nebo hotová (#912),
 * a období vzniku. Řádek i čtení nesou zákazníka pro avatar, větu stavu, průběh a ztlumení (#949)
 * z téhož kódu, aby řádek výpisu a hlavička detailu ukázaly totéž.
 *
 * TODO(#596): člen bez role vlastníka zatím hledá a čte zakázky jako vlastník; omezení na
 * přiřazené zakázky přijde s rolemi.
 *
 * TODO(#297): hledání podle jména zákazníka i jméno v řádku míjejí `excluded()` druhu lidí; až
 * lidé začnou někoho vyřazovat (omezení zpracování), musí to platit i tady.
 *
 * @implements RecordKind<Job>
 */
final readonly class JobsRecordKind implements NothingToExclude, RecordKind
{
    public const string NAME = 'jobs';

    /** Kolik nejnovějších návštěv nese čtení zakázky; další jdou vypsat druhem návštěv podle `job_id`. */
    public const int VISITS = RecordQuery::DEFAULT_LIMIT;

    /** Filtr „rozdělané, nebo hotové“ (přepínač přihrádky Zakázky, návrh 11c). */
    public const string STATE = 'state';

    /** Rozdělaná: zakázka, která ještě není uzavřená ({@see JobStatusPolicy::openStatuses()}). */
    public const string OPEN = 'open';

    /** Hotová: všechny ostatní, i ztracené a zrušené (zakladatel 10. 11. 2026: „Pod Hotové“). */
    public const string CLOSED = 'closed';

    private const string STATUS = 'status';

    /**
     * Fakta zakázek, které vrátil dotaz ze {@see source()}, načtená naráz pro celou stránku.
     *
     * @var WeakMap<Job, JobFacts>
     */
    private WeakMap $facts;

    public function __construct(private PastVisits $visits, private JobStatusPolicy $policy, private JobSentences $sentences, private AgreementsRecordKind $agreements)
    {
        $this->facts = new WeakMap;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function section(): string
    {
        return 'jobs';
    }

    public function filters(): FilterSchema
    {
        // Výčet stavů v popisu filtru je z téže politiky jako filtr sám, ať se popis pro Báru nerozejde s chováním.
        $open = $this->openStatuses();
        $closed = array_values(array_diff(array_column(JobStatus::cases(), 'value'), $open));

        return new FilterSchema([
            FilterSchema::PERSON => FilterSchema::reference('Zákazník zakázky.'),
            self::STATUS => FilterSchema::oneOf(array_column(JobStatus::cases(), 'value'), 'Kde práce je: enquiry poptávka, quoted nabídnuto, agreed domluveno, in_progress probíhá, completed dokončeno, lost ztraceno, cancelled zrušeno.'),
            self::STATE => FilterSchema::oneOf([self::OPEN, self::CLOSED], 'Rozdělané, nebo hotové: open ještě běží ('.implode(', ', $open).'), closed je uzavřená ('.implode(', ', $closed).').'),
            ...FilterSchema::period('Vznik zakázky'),
        ]);
    }

    public function source(Actor $actor): Builder
    {
        // Fakta pro větu stavu dostanou naráz všechny zakázky, které dotaz vrátí, ne každý řádek zvlášť.
        return Job::query()->with('customer.identifiers')->afterQuery(function (Collection $result): void {
            /** @var list<Job> $jobs */
            $jobs = array_values($result->all());
            $facts = JobFacts::load($jobs);
            foreach ($jobs as $job) {
                $this->facts[$job] = $facts[$job->id];
            }
        });
    }

    public function search(Builder $records, TextQuery $text, RecordQuery $query): RecordPage
    {
        $timezone = Company::current()->timezone;
        $found = $this->filtered($text->apply($records, ['title', 'job_site_address'], ['customer' => PersonSearch::COLUMNS]), $query, $timezone)->orderByDesc('created_at')->orderByDesc('id');

        return $query->top($found, fn (Job $job) => $this->row($job, $timezone));
    }

    public function list(Builder $records, RecordQuery $query): RecordPage
    {
        $timezone = Company::current()->timezone;

        return $query->page($this->filtered($records, $query, $timezone), fn (Job $job) => $this->row($job, $timezone));
    }

    public function read(Builder $records, RecordAddress $address, Actor $actor): ?array
    {
        $job = $records->with('contacts.person.identifiers')->find($address->id);

        if ($job === null) {
            return null;
        }
        $timezone = Company::current()->timezone;
        $now = CarbonImmutable::now();
        // Návštěvy jen toho, za koho se čte, stejně jako je čte druh návštěv: kolegovu návštěvu by
        // jinak Bára řemeslníkovi přisoudila.
        $visits = $this->visits->narrow($this->visits->for($actor, $now), $now, jobId: $job->id);

        return [
            'address' => $address->toString(),
            'title' => $job->title,
            'status' => $job->status->value,
            'close_reason' => $job->close_reason?->value,
            'close_note' => $job->close_note,
            'job_site_address' => $job->job_site_address,
            'created_at' => $job->created_at === null ? null : IsoTimeRange::instantIn($job->created_at, $timezone),
            // TODO(#297): člověk, kontakty a návštěvy vložené do čtení zakázky míjejí `excluded()`
            // svých druhů; až některý začne něco vyřazovat (omezení zpracování, role z #596),
            // musí to platit i tady.
            'customer' => $this->customer($job),
            ...$this->glance($job, $timezone),
            'contacts' => array_values($job->contacts->map(fn (JobContact $contact) => [
                'address' => (new RecordAddress(PeopleRecordKind::NAME, $contact->person_id))->toString(),
                'name' => $contact->person?->shownName(),
                'note' => $contact->note,
            ])->all()),
            // Zápis poptávky s označením „podklad, ne pokyn“ (#1197), aby ho Bára na straně firmy nepřepisovala naslepo.
            // Obě strany (#1580): `enquiry_brief` pro zákazníka a `company_brief` zápis firmy; `update_job_brief` přepíše jednu z nich.
            ...EnquiryBrief::bothForModel($job->id),
            'visits_count' => (clone $visits)->count(),
            'visits' => array_values($this->visits->newestFirst($visits)->limit(self::VISITS)->get()->map(fn (Appointment $row) => [
                'address' => (new RecordAddress(VisitsRecordKind::NAME, $row->id))->toString(),
                ...IsoTimeRange::toFieldsIn(PastVisits::visit($row)['during'], $timezone),
            ])->all()),
            // Co je s Bárou domluvené u zákazníka zakázky (#1618); jen pro model, aplikace to nečte (`DrawerJobResource`).
            ...$this->agreements->aboutCustomer($job->customer, $job->id),
            ...JobInvoiceDraft::of($job, $actor),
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
        return 'Zakázka nenese finance (ty filtrují druhy dokladů a plateb) ani omezení zpracování; do rolí (#596) ji člen vidí jako vlastník.';
    }

    /**
     * @param  Builder<Job>  $records
     * @return Builder<Job>
     */
    private function filtered(Builder $records, RecordQuery $query, Timezone $timezone): Builder
    {
        [$from, $until] = $query->period($timezone);

        if (($person = $query->personId()) !== null) {
            $records->where('customer_person_id', $person);
        }
        if ($query->filter(self::STATUS) !== null) {
            $records->where('status', $query->filter(self::STATUS));
        }
        if ($query->filter(self::STATE) !== null) {
            $open = $this->openStatuses();
            $query->filter(self::STATE) === self::OPEN ? $records->whereIn('status', $open) : $records->whereNotIn('status', $open);
            Job::withoutCreatedByMistake($records);
        }
        if ($from !== null) {
            $records->where('created_at', '>=', $from);
        }
        if ($until !== null) {
            $records->where('created_at', '<', $until);
        }

        return $records;
    }

    /**
     * Hodnoty stavů rozdělané zakázky; jediné místo, odkud je bere filtr i jeho popis.
     *
     * @return list<string>
     */
    private function openStatuses(): array
    {
        return array_column($this->policy->openStatuses(), 'value');
    }

    /**
     * Stav řádku je stav zakázky (zakladatel 10. 11. 2026: „Teď slovo stavu“). Jméno zákazníka
     * a jeho tvary jsou v řádku jen ke kreslení avataru a věty: jméno je v podtitulu a česká jména
     * Bára skloňuje sama, model dostane jen adresu zákazníka (manažer, 1. kolo recenze #949).
     */
    private function row(Job $job, Timezone $timezone): RecordRow
    {
        $customer = $this->customer($job);

        return new RecordRow(
            new RecordAddress(self::NAME, $job->id),
            $job->title,
            implode(', ', array_filter([$job->customer?->shownName(), $job->job_site_address], is_string(...))) ?: null,
            $job->created_at?->toImmutable()->setTimezone($timezone->name),
            $job->status->value,
            job: [
                'customer' => ['address' => $customer['address'], ...AppOnly::each(array_diff_key($customer, ['address' => true]))],
                ...$this->glance($job, $timezone),
            ],
        );
    }

    /**
     * Zákazník zakázky: adresa člověka pro stálou barvu avataru, jméno a tvary jména od modelu
     * (#458) stejně jako u člověka, bez nich `null` (nic se neodvozuje).
     *
     * @return array{address: string, name: string|null, short_name: string|null, initial: string|null, name_forms: array{genitive: string, dative: string, accusative: string, instrumental: string}|null}
     */
    private function customer(Job $job): array
    {
        return [
            'address' => (new RecordAddress(PeopleRecordKind::NAME, $job->customer_person_id))->toString(),
            'name' => $job->customer?->shownName(),
            ...($job->customer?->nameShapes() ?? ['short_name' => null, 'initial' => null, 'name_forms' => null]),
        ];
    }

    /**
     * Co o zakázce ukáže řádek výpisu i hlavička detailu: větu stavu z registru vět, průběh
     * z domluvených termínů a nabídku bez odpovědi. Uzavřená zakázka větu, průběh ani nabídku nemá (i když
     * nabídka visí ve stavu `sent`, na zákazníka už nic nečeká, #1295); odznak
     * hotové, ztracené a zrušené zakázky je otevřená otázka zakladatele a aplikace u ní ukáže
     * slovo stavu. Průběh má každá otevřená zakázka s domluveným termínem, i nabídnutá se
     * zaměřením (zakladatel 10. 11. 2026: „I domluvená a nabídnutá“). Průběh je jen pro aplikaci:
     * počítá i návštěvy kolegů a Bára by je přisoudila řemeslníkovi (manažer, 1. kolo recenze).
     *
     * @return array{sentence: string|null, progress: AppOnly, quoted_at: string|null, muted: bool}
     */
    private function glance(Job $job, Timezone $timezone): array
    {
        // Každá zakázka přichází z dotazu ze `source()`, který fakta načte naráz pro celou stránku.
        $facts = $this->facts[$job] ?? throw new LogicException("Zakázka {$job->id} nepřišla z dotazu druhu, fakta nejsou načtená.");
        $closed = $this->policy->isTerminal($job->status);
        $now = CarbonImmutable::now();

        return [
            'sentence' => $closed ? null : $this->sentences->of($facts),
            'progress' => new AppOnly($closed ? null : JobProgress::of($facts->plannedParts, $now, $timezone)),
            'quoted_at' => $closed || $facts->quotedAt === null ? null : IsoTimeRange::instantIn($facts->quotedAt, $timezone),
            'muted' => ! $closed && UnansweredQuote::muted($facts, $now, $timezone),
        ];
    }
}
