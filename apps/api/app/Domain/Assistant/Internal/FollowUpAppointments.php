<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\ConfirmsOfferedTime;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Support\Time\TimeRange;

/**
 * Termíny, na které odkazuje karta, ke které navazující tah patří ({@see TurnFollowUps}); které to jsou,
 * říká karta, ne model. Karta je z místnosti zákazníka tahu, takže jsou to termíny tohoto zákazníka. Běžný tah, karta bez termínu nebo nečitelný obsah karty: žádné. Čte ve firmě
 * z `CompanyContext::run()` volajícího.
 */
final readonly class FollowUpAppointments
{
    public function __construct(private TurnFollowUps $followUps, private ProposalTypes $types) {}

    /** @return list<string> */
    public function of(AssistantTurn $turn): array
    {
        $proposal = $this->card($turn);
        try {
            return $proposal === null ? [] : ($this->types->find($proposal->type)?->appointmentIds($proposal) ?? []);
        } catch (Rejection) {
            return [];
        }
    }

    /**
     * Z termínů karty ty, které čekají na zákazníka tahu (např. po potvrzení jiného času podržení, #1184).
     *
     * @return list<string>
     */
    public function awaitingCustomer(AssistantTurn $turn): array
    {
        $ids = $this->of($turn);

        /** @var list<string> */
        return $ids === [] ? [] : Appointment::query()->whereKey($ids)->where('state', AppointmentState::AwaitingCustomer->value)->pluck('id')->all();
    }

    /** Podržení, které navazující tah přesouvá: karta odkazuje na jediný termín a ten pořád čeká na řemeslníka; jinak `null`. */
    public function movedHold(AssistantTurn $turn): ?Appointment
    {
        $ids = $this->of($turn);

        return count($ids) === 1
            ? Appointment::query()->whereKey($ids[0])->where('state', AppointmentState::AwaitingTradesman->value)->first()
            : null;
    }

    /** Vlastní slova řemeslníka v odpovědi na kartu, ke které tah patří ({@see Answer::ownWords()}); `null` po ťuknutí na volbu. */
    public function tradesmanWords(AssistantTurn $turn): ?string
    {
        return Answer::ownWords($this->card($turn)->answer ?? []);
    }

    /**
     * Termín a čas, který řemeslník na kartě tahu potvrdil tlačítkem ({@see ConfirmsOfferedTime}), když se příkaz karty
     * provedl a termín z karty teď čeká na zákazníka tahu (review #1389 S3); jinak `null`. Jestli má termín pořád
     * ten čas, posoudí volající.
     *
     * @return array{appointment_id: string, parts: non-empty-list<TimeRange>}|null
     */
    public function confirmedTime(AssistantTurn $turn): ?array
    {
        $card = $this->card($turn);
        $type = $card === null ? null : $this->types->find($card->type);
        $confirmed = $card?->outcome === SettlementOutcome::Answered && $type instanceof ConfirmsOfferedTime ? $type->confirmedTime($card->payload, $card->answer ?? []) : null;

        return $confirmed !== null && in_array($confirmed['appointment_id'], $this->awaitingCustomer($turn), true) ? $confirmed : null;
    }

    private function card(AssistantTurn $turn): ?Proposal
    {
        $proposalId = $this->followUps->of($turn);

        return $proposalId === null ? null : Proposal::query()->find($proposalId);
    }
}
