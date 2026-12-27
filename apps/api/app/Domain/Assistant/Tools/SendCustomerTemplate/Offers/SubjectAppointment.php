<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers;

use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Jobs\JobLookup;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Termín z tvrzení `appointment` nabídky šablony ({@see TemplateOffer::claims()}): ID od modelu se přijme, jen když
 * termín patří zákazníkovi subjektu tahu (u zakázky jen termín té zakázky) a ještě nezačal. Zakázku jiného zákazníka
 * nenajde. Jaký stav termínu šablona chce, hlídá modul nabídky. Čte ve firmě z `CompanyContext::run()` volajícího.
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final readonly class SubjectAppointment
{
    public function __construct(private JobLookup $jobs) {}

    /**
     * Budoucí termín `$id` zákazníka z ohniska `$focus`, nebo `null`.
     *
     * @param  Focus  $focus
     */
    public function find(string $id, array $focus): ?Appointment
    {
        $appointment = Str::isUuid($id) ? Appointment::query()->whereKey($id)->first() : null;
        $personId = $focus['person_id'];
        $jobId = $focus['job_id'];
        if ($appointment === null || $personId === null || ($jobId !== null && $jobId !== $appointment->job_id)) {
            return null;
        }

        return $this->jobs->ofPerson($personId, $appointment->job_id) !== null && $appointment->startsAt() > CarbonImmutable::now() ? $appointment : null;
    }

    /**
     * Zakázka termínu z `$ids` ({@see TemplateOffer::jobId()}).
     *
     * @param  array<string, string>  $ids
     */
    public static function jobId(array $ids): ?string
    {
        $id = $ids['appointment'] ?? '';

        return Str::isUuid($id) ? Appointment::query()->find($id)?->job_id : null;
    }
}
