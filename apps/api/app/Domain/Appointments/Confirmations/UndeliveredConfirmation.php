<?php

namespace App\Domain\Appointments\Confirmations;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Appointments\Consumers\ConsumerActions;
use App\Domain\Appointments\Notices\NoticedAppointment;
use App\Domain\Appointments\Notices\NoticedAppointments;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;

/**
 * Bára zákazníkovi potvrzení termínu do jeho začátku nedoručí a řekne to řemeslníkovi (zakladatel
 * 9. 11. 2026: „Jako připomínka (Recommended)“, #673): stejnou zprávou řemeslníkovi (`notice`), jakou
 * mu oznamuje změny termínů. Jedna na termín, ať ji řekne při zařazení, nebo až při stažení.
 */
final readonly class UndeliveredConfirmation
{
    /** Důvody stažení, kvůli kterým potvrzení do začátku termínu neodejde. */
    public const array REASONS = [ClaimMessage::PAST_VALID_UNTIL, ClaimMessage::INITIATION_CLOSED];

    private const array ASK = [' Napiš nebo zavolej, ať to ví.', ' Napište nebo zavolejte, ať to ví.'];

    /** Bára čeká na odpověď na otázku o víkendu, takže nic neslibuje napevno. */
    private const array DEPENDS_ON_WEEKEND = [
        ' Ode mě se to včas dozví, jen když mi dovolíš psát i o víkendu. Zvlášť se tě na to ptám. Jinak napiš nebo zavolej, ať to ví.',
        ' Ode mě se to včas dozví, jen když mi dovolíte psát i o víkendu. Zvlášť se vás na to ptám. Jinak napište nebo zavolejte, ať to ví.',
    ];

    public function __construct(
        private Actions $actions,
        private ConsumerActions $consumerActions,
        private NoticedAppointments $noticed,
        private AssistantPersonas $personas,
    ) {}

    /** @param  bool  $dependsOnWeekend  zpráva může odejít, když řemeslník na otázku o víkendu odpoví „smí“ */
    public function tell(string $companyId, string $appointmentId, bool $dependsOnWeekend = false): void
    {
        $actor = Actor::system($companyId);
        $key = "appointment:{$appointmentId}:confirmation_undelivered";

        // Text je z dnešního jména a persony: stejný klíč s jiným textem by byl konflikt a zasekl konzumenta.
        if ($this->actions->completed($actor, RaiseProposal::class, $key) !== null) {
            return;
        }
        $noticed = $this->noticed->of($appointmentId);
        if ($noticed === null) {
            return;
        }
        $who = $noticed->customer ?? 'Zákazník';
        $text = "{$who} ještě neví, že termín {$noticed->start} platí".$this->ending($noticed, $this->personas->of($companyId)->tradesmanAddress, $dependsOnWeekend);

        // TODO(#296): jméno v textu návrhu i ve vstupu `RaiseProposal` smaže až redakce při výmazu člověka (ADR 0040).
        $this->consumerActions->run($actor, new RaiseProposal(NoticeType::NAME, AppointmentSubject::NAME, $appointmentId, ['text' => $text], $key), $key);
    }

    /** Dokud termín nezačal, Bára mluví o tom, co bude; od začátku o tom, co se nepovedlo. */
    private function ending(NoticedAppointment $noticed, TradesmanAddress $address, bool $dependsOnWeekend): string
    {
        if (now() >= $noticed->startsAt) {
            return '. Včas se mi to říct nepodařilo.'.$address->pick(...self::ASK);
        }

        return $dependsOnWeekend ? '.'.$address->pick(...self::DEPENDS_ON_WEEKEND) : ', a ode mě se to do začátku nedozví.'.$address->pick(...self::ASK);
    }
}
