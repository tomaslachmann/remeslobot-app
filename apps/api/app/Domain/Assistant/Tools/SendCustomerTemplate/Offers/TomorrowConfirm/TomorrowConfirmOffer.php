<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TomorrowConfirm;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\DayBefore\TomorrowConfirmTemplate;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;
use App\Domain\Company\Company;
use App\Domain\Jobs\JobLookup;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Připomenutí domluveného termínu z myšlení ({@see TomorrowConfirmTemplate}, neutrální šablona, #227). Neutrální
 * šablona nesmí nést nic nového (zakladatel 5. 11. 2026: „Neutrální šablony sama (Recommended)“), proto tvrzení
 * termínu musí být termín, který platí jako domluvený ({@see Appointment::standsAgreed()}), ještě nezačal a patří
 * zákazníkovi subjektu tahu. Termín čekající na jednu ze stran, uvolněný nebo cizí šablonu nepustí. Zpráva může
 * čekat ve frontě (tiché hodiny, okno na vrácení), proto klíč zprávy nese ID termínu ({@see messageKey()}) a přeověření
 * před odesláním ji zastaví, když termín mezitím přestal platit (review #1261 B1).
 */
final readonly class TomorrowConfirmOffer implements TemplateOffer
{
    public const string NOT_AGREED = 'Termín %s není domluvený termín tohoto zákazníka, který ještě nezačal. Připomenout jde jen domluvený termín; nic neodešlo.';

    public function name(): string
    {
        return TomorrowConfirmTemplate::NAME;
    }

    public function description(): string
    {
        return 'připomenutí domluveného termínu, zákazník se dozví den a čas a že s ním počítáme (tvrzení appointment: domluvený termín zákazníka)';
    }

    public function claimKinds(): array
    {
        return ['appointment'];
    }

    public function claims(array $ids, array $focus): array|string
    {
        $id = $ids['appointment'] ?? '';
        $appointment = Str::isUuid($id) ? Appointment::query()->whereKey($id)->first() : null;
        if ($appointment === null || ! $this->ofSubject($appointment, $focus['person_id'], $focus['job_id']) || ! $appointment->standsAgreed() || $appointment->startsAt() <= CarbonImmutable::now()) {
            return sprintf(self::NOT_AGREED, $id);
        }

        return [AppointmentTime::in(Company::current()->timezone, $appointment->startsAt())];
    }

    public function messageKey(array $ids, string $key): string
    {
        return AppointmentMessageKey::of($key, $ids['appointment'] ?? '');
    }

    /** Patří termín zákazníkovi subjektu `$personId` (a u zakázky zakázce `$jobId`)? Zakázku jiného zákazníka nenajde. */
    private function ofSubject(Appointment $appointment, ?string $personId, ?string $jobId): bool
    {
        return $personId !== null && ($jobId === null || $jobId === $appointment->job_id)
            && app(JobLookup::class)->ofPerson($personId, $appointment->job_id) !== null;
    }
}
