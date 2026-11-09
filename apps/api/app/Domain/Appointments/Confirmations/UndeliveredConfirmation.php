<?php

namespace App\Domain\Appointments\Confirmations;

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Consumers\ConsumerActions;
use App\Domain\Appointments\Notices\NoticedAppointments;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;

/**
 * Bára zákazníkovi potvrzení termínu do jeho začátku nedoručí a řekne to řemeslníkovi (zakladatel
 * 9. 11. 2026: „Jako připomínka (Recommended)“, #673): stejnou zprávou řemeslníkovi (`notice`), jakou
 * mu oznamuje změny termínů. Jedna na termín, ať ji řekne při zdržení, nebo až při stažení.
 */
final readonly class UndeliveredConfirmation
{
    /** Řemeslník zahajování zpráv vypnul: kód odmítnutí při zařazení i důvod stažení. */
    public const string INITIATION_CLOSED = 'initiation_closed';

    /** Důvody stažení, kvůli kterým potvrzení do začátku termínu neodejde. */
    public const array REASONS = [ClaimMessage::PAST_VALID_UNTIL, self::INITIATION_CLOSED];

    private const array SAID = ['potvrzení jsem nestihla poslat včas.', 'potvrzení jsem nestihl poslat včas.'];

    private const array ASK = [' Napiš nebo zavolej, ať to ví.', ' Napište nebo zavolejte, ať to ví.'];

    public function __construct(
        private ConsumerActions $actions,
        private NoticedAppointments $noticed,
        private AssistantPersonas $personas,
    ) {}

    public function tell(string $companyId, string $appointmentId): void
    {
        $noticed = $this->noticed->of($appointmentId);
        if ($noticed === null) {
            return;
        }
        $persona = $this->personas->of($companyId);
        $who = $noticed->customer ?? 'Zákazník';
        $text = "{$who} ještě neví, že termín {$noticed->start} platí: ".$persona->gender->pick(...self::SAID).$persona->tradesmanAddress->pick(...self::ASK);
        $key = "appointment:{$appointmentId}:confirmation_undelivered";

        // TODO(#296): jméno v textu návrhu i ve vstupu `RaiseProposal` smaže až redakce při výmazu člověka (ADR 0040).
        $this->actions->run(Actor::system($companyId), new RaiseProposal(NoticeType::NAME, AppointmentSubject::NAME, $appointmentId, ['text' => $text], $key), $key);
    }
}
