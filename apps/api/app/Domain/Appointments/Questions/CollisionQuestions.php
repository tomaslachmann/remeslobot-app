<?php

namespace App\Domain\Appointments\Questions;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\Consumers\TradesmanQuestions;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;

/**
 * Otázka řemeslníkovi ke srážce podržení, které čeká na řemeslníka, s jiným čekajícím termínem
 * (rozhodnutí zakladatele 3 v #27): jediné místo, které určí její obsah. Založí ji konzument logu
 * ({@see TradesmanQuestions}); nástroj podržení podle druhu obsahu pozná, že otázka vznikne
 * a nahradí předání tahu (rozhodnutí k PR #401, srážka termínu v tahu zákazníka).
 *
 * Nabídku za zákazníka řemeslník potvrdit nemůže: návrh řešení ji nechá a podržení prohraje
 * srážku (`appointment_offer_collision`); jinak čas dostane dřívější podržení
 * (`appointment_collision`). Když dřívější termín chybí, otázka srážky nejde složit a řemeslník
 * dostane aspoň otázku k podržení (`appointment_request`: potvrdit, jiný čas, nebo odmítnout),
 * aby čekající podržení nezůstalo bez otázky (fail-closed).
 *
 * TODO(#352): místo otázky návrh řešení parťáka, se kterým řemeslník souhlasí, nebo ho změní.
 */
final readonly class CollisionQuestions
{
    private const string HOLDS = 'appointment_collision';

    private const string OFFER = 'appointment_offer_collision';

    private const string FALLBACK = 'appointment_request';

    public function __construct(private AlternativeSlots $alternatives) {}

    /** Druh obsahu otázky ke srážce s termínem `$keptId`. Čte ve firmě volajícího. */
    public function kind(string $keptId): string
    {
        return self::kindFor(Appointment::query()->find($keptId));
    }

    /**
     * Obsah otázky ke srážce podržení `$appointment` s dřívějším termínem `$kept` (`null`, když
     * chybí). Verze termínů jsou z doby otázky, aby stará odpověď nezměnila novější čas. Jiné časy
     * mají posun pásma firmy: aplikace je ukazuje tak, jak jsou napsané.
     *
     * @return array<string, mixed>
     */
    public function payload(Appointment $appointment, ?Appointment $kept): array
    {
        $question = ['kind' => self::kindFor($kept), 'appointment_id' => $appointment->id, 'version' => $appointment->version];

        if ($kept === null) {
            return $question;
        }
        $timezone = Company::current()->timezone;

        return [
            ...$question,
            'kept_appointment_id' => $kept->id,
            'kept_version' => $kept->version,
            'alternatives' => array_map(fn (TimeRange $slot) => IsoTimeRange::toFieldsIn($slot, $timezone), $this->alternatives->for($appointment)),
        ];
    }

    private static function kindFor(?Appointment $kept): string
    {
        return match (true) {
            $kept === null => self::FALLBACK,
            $kept->state === AppointmentState::AwaitingCustomer => self::OFFER,
            default => self::HOLDS,
        };
    }
}
