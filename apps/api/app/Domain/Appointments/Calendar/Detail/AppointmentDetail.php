<?php

namespace App\Domain\Appointments\Calendar\Detail;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Calendar\PastVisits;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Jobs\Briefs\BriefSide;
use App\Domain\Jobs\Briefs\EnquiryBrief;
use App\Domain\Jobs\Job;
use App\Domain\Notebook\NotebookEntry;
use App\Domain\People\Person;
use App\Domain\Quotes\SentQuotes;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Detail termínu po klepnutí na kalendář (#605, návrh 7f): co karta ukáže nad tím, co nese blok. Jen čtení, ve firmě
 * z kontextu (RLS): termín cizí firmy je pro ni neexistující. Každý člen firmy čte každý termín firmy (role zatím
 * nejsou). Termín se čte v jakémkoli stavu, i zrušený nebo uvolněný: blok ho mohl ukázat chvíli předtím.
 *
 * Na koho termín čeká, říká `state`; kdo čas navrhl `proposed_by` a do kdy čekání platí `hold_expires_at`. Odkud
 * poptávka přišla, je zdroj zakázky (`job.source`, kanál první zprávy, nebo `manual`). Poznámka, materiál, nabídka
 * a údaje návštěvy patří celé zakázce. Kontakt zákazníka je v zápisu pro čtení jako v detailu člověka v Šuplíku.
 *
 * @phpstan-import-type VisitInvoice from VisitFacts
 *
 * @phpstan-type Detail array{id: string, kind: string, state: string, parts: list<array{starts_at: string, ends_at: string}>, proposed_by: string, hold_expires_at: string|null, replaces_appointment_id: string|null, job: array{address: string, title: string, source: string, job_site_address: string|null}, customer: array{address: string, name: string|null, initial: string|null, identifiers: list<array{type: string, value: string}>}|null, enquiry_note: string|null, company_note: string|null, materials: list<array{list: string, text: string, amount: string|null}>, quote: array{payable: string|null, state: string}|null, visit: array{photo_count: int, invoices: list<VisitInvoice>}|null}
 */
final readonly class AppointmentDetail
{
    public function __construct(private PastVisits $visits) {}

    /** @return Detail|null `null` = termín ve firmě není */
    public function of(string $appointmentId): ?array
    {
        $appointment = Appointment::query()->find($appointmentId);
        if ($appointment === null) {
            return null;
        }
        $job = Job::query()->with('customer.identifiers')->find($appointment->job_id) ?? throw new LogicException("Termín {$appointment->id} bez zakázky.");
        $zone = Company::current()->timezone;
        $now = CarbonImmutable::now($zone->name);
        $visited = $this->visits->all($now)->whereKey($appointment->id)->exists();

        return [
            ...$appointment->facts($zone),
            'kind' => $appointment->kind->value,
            'proposed_by' => $appointment->proposed_by->value,
            'hold_expires_at' => $appointment->hold_expires_at === null ? null : IsoTimeRange::instantIn($appointment->hold_expires_at, $zone),
            'replaces_appointment_id' => $appointment->replaces_appointment_id,
            'job' => [
                'address' => (new RecordAddress(JobsRecordKind::NAME, $job->id))->toString(),
                'title' => $job->title,
                'source' => $job->source_channel,
                'job_site_address' => $job->job_site_address,
            ],
            'customer' => self::customer($job->customer),
            'enquiry_note' => EnquiryBrief::ofJob($job->id)?->about,
            'company_note' => EnquiryBrief::ofJob($job->id, BriefSide::Company)?->about,
            'materials' => self::materials($job->id),
            'quote' => self::quote($job->id, $zone->localDate($now)),
            'visit' => $visited ? VisitFacts::ofJob($job->id, $zone->localDate($now)) : null,
        ];
    }

    /** @return array{address: string, name: string|null, initial: string|null, identifiers: list<array{type: string, value: string}>}|null */
    private static function customer(?Person $person): ?array
    {
        return $person === null ? null : [
            'address' => (new RecordAddress(PeopleRecordKind::NAME, $person->id))->toString(),
            'name' => $person->shownName(),
            'initial' => $person->initial,
            'identifiers' => $person->shownIdentifiers(),
        ];
    }

    /**
     * Materiál a věci k zakázce: otevřené záznamy Zápisníku u zakázky v libovolném seznamu, od nejstaršího.
     *
     * @return list<array{list: string, text: string, amount: string|null}>
     */
    private static function materials(string $jobId): array
    {
        return array_values(NotebookEntry::query()->where('job_id', $jobId)->where('state', NotebookEntry::OPEN)
            ->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (NotebookEntry $entry) => ['list' => $entry->list, 'text' => $entry->text, 'amount' => $entry->amount()])->all());
    }

    /**
     * Nejnovější odeslaná nabídka zakázky: částka její poslední odeslané verze (ne rozpracovaného konceptu) a stav, jak
     * ho vidí zákazník; `null`, dokud žádná nabídka neodešla.
     *
     * @return array{payable: string|null, state: string}|null
     */
    private static function quote(string $jobId, LocalDate $today): ?array
    {
        $facts = SentQuotes::factsOfJob($jobId, $today);
        $newest = $facts === [] ? null : $facts[array_key_last($facts)];

        return $newest === null ? null : ['payable' => SentQuotes::latest($newest['id'])?->spokenPayable(), 'state' => $newest['state']];
    }
}
