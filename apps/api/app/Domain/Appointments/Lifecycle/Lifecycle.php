<?php

namespace App\Domain\Appointments\Lifecycle;

use App\Domain\Actions\Rejection;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Events\AppointmentAgreed;
use App\Domain\Appointments\Events\AppointmentCancelled;
use App\Domain\Appointments\Events\AppointmentHoldExtended;
use App\Domain\Appointments\Events\AppointmentReleased;
use App\Domain\Appointments\Parties\Party;
use App\Domain\Appointments\Side;
use App\Domain\Appointments\Timers\ReleaseUnconfirmed\ReleaseUnconfirmed;
use App\Domain\Calendar\AppointmentState;

/**
 * Stavový automat termínu (datový model §9.1, rozhodnutí zakladatele v #27). Jediné místo,
 * které podle stavu a strany rozhoduje, co příkaz udělá; akce se podle aktéra nevětví.
 *
 * - Potvrdit smí strana, na kterou termín čeká; tím je domluvený.
 * - Navrhnout jiný čas smí kterákoli strana: termín pak čeká na druhou stranu. U domluveného
 *   termínu vznikne nový termín a původní zůstane domluvený, dokud druhá strana přesun nepotvrdí.
 * - Odmítnout smí strana, na kterou termín čeká; strana řemeslníka smí uvolnit termín čekající na
 *   zákazníka (odpověď „Uvolnit“, nebo parťák podle dohody). Obojí termín uvolní.
 * - Domluvený termín smí zrušit kterákoli strana; jeho čekající přesun pak uvolní systém. Zákazník zrušením stáhne i vlastní čekající
 *   žádost (podržení nebo přesun); u přesunu původní domluvený platí dál.
 * - Termín čekající na řemeslníka po lhůtě uvolní systém. O termínu čekajícím na zákazníka po lhůtě
 *   rozhodne dohoda (zakladatel 23. 12. 2026, #231): parťák ho uvolní, nebo se zeptá řemeslníka. Odpověď „Ještě
 *   počkat“ lhůtu jednou prodlouží; po ní, nebo když termín začne bez potvrzení, ho uvolní systém
 *   (zakladatel 3. 11. 2026, bod 7, a k review #185, kolo 2).
 * - Systém uvolní čekající přesun se zrušeným původním termínem (bod 2) a podržení, jehož čas
 *   dostal jiný, domluvený termín (bod 8). Podržení, které prohrálo srážku s čekající nabídkou,
 *   uvolní řemeslník souhlasem s návrhem řešení srážky (#352; review #348, kolo 4; rozhodnutí manažera
 *   z „proste idealni asistent“).
 * - Termín domluvený mimo aplikaci (po telefonu, osobně) zapíše strana řemeslníka jako domluvený i za zákazníka,
 *   který už souhlasil jinde (`record_agreed`, #1598; zakladatel 25. 11. 2026: „Sama na výslovný pokyn
 *   (Doporučeno)“). Jediný přechod do domluveného bez potvrzení strany, na kterou termín čeká; událost nese
 *   `agreed_outside_app`, aby zákazník nedostal potvrzení. Kdo ho smí zavolat, hlídá akce `RecordAgreedAppointment`.
 */
final class Lifecycle
{
    /** @throws Rejection */
    public static function transition(Command $command, AppointmentState $from, ?Side $side): Transition
    {
        return self::find($command, $from, $side) ?? throw self::notAllowed($command, $from);
    }

    /** Dovolí automat příkaz v tomto stavu za tuto stranu? Pro nabídku kroků (stránka termínu v portálu, #35). */
    public static function allows(Command $command, AppointmentState $from, ?Side $side): bool
    {
        return self::find($command, $from, $side) !== null;
    }

    private static function find(Command $command, AppointmentState $from, ?Side $side): ?Transition
    {
        foreach (self::transitions() as $transition) {
            if ($transition->command === $command && $transition->from === $from && $transition->side === $side) {
                return $transition;
            }
        }

        return null;
    }

    /**
     * Domluvený je termín, který potvrdila strana, na kterou čekal: do domluveného ho převede jen
     * aktér, který za tuto stranu jedná (`$side` z modulu aktéra, {@see Party::side()}). Hlídá
     * každou cestu do domluveného, i tu, která si přechod vybrala bez strany aktéra (#753).
     *
     * @throws Rejection
     */
    public static function requireConfirmingSide(Transition $transition, ?Side $side): void
    {
        if ($transition->to === AppointmentState::Agreed && $side !== $transition->side) {
            throw self::notAllowed($transition->command, $transition->from);
        }
    }

    private static function notAllowed(Command $command, AppointmentState $from): Rejection
    {
        return new Rejection('transition_not_allowed', 'Tenhle krok termín v tomto stavu nedovolí.', [
            'command' => $command->value,
            'state' => $from->value,
        ]);
    }

    /** @return list<Transition> */
    public static function transitions(): array
    {
        $table = [new Transition(Command::Expire, AppointmentState::AwaitingTradesman, null, AppointmentState::Released, AppointmentReleased::class, endReason: EndReason::Expired)];

        foreach (Side::cases() as $side) {
            $awaited = $side->awaiting();
            $other = $side->other()->awaiting();
            $table[] = new Transition(Command::Confirm, $awaited, $side, AppointmentState::Agreed, AppointmentAgreed::class);
            $table[] = new Transition(Command::Decline, $awaited, $side, AppointmentState::Released, AppointmentReleased::class, endReason: EndReason::Declined);
            $table[] = new Transition(Command::Propose, $awaited, $side, $other);
            $table[] = new Transition(Command::Propose, $other, $side, $other);
            $table[] = new Transition(Command::Propose, AppointmentState::Agreed, $side, $other, replacement: true);
            $table[] = new Transition(Command::Cancel, AppointmentState::Agreed, $side, AppointmentState::Cancelled, AppointmentCancelled::class, endReason: EndReason::Cancelled);
        }
        $table[] = new Transition(Command::Release, AppointmentState::AwaitingCustomer, Side::Tradesman, AppointmentState::Released, AppointmentReleased::class, endReason: EndReason::Released);
        $table[] = new Transition(Command::RecordAgreed, AppointmentState::AwaitingCustomer, Side::Tradesman, AppointmentState::Agreed, AppointmentAgreed::class, eventPayload: [AppointmentAgreed::OUTSIDE_APP => true]);
        // Zákazník stáhne vlastní čekající žádost, nové podržení i přesun (zakladatel k review #185: „může taky“).
        $table[] = new Transition(Command::Cancel, AppointmentState::AwaitingTradesman, Side::Customer, AppointmentState::Released, AppointmentReleased::class, endReason: EndReason::Withdrawn);
        // Rozhodnutí zakladatele 3. 11. 2026, druhá část (#27): „Ještě počkat“ (bod 7), přesun se
        // zrušeným původním (bod 2) a prohraná srážka (bod 8).
        $table[] = new Transition(Command::ReleaseReturned, AppointmentState::AwaitingTradesman, null, AppointmentState::Released, AppointmentReleased::class, endReason: EndReason::AssignmentReturned);
        $table[] = new Transition(Command::Extend, AppointmentState::AwaitingCustomer, Side::Tradesman, AppointmentState::AwaitingCustomer, AppointmentHoldExtended::class, timer: ReleaseUnconfirmed::NAME);
        $table[] = new Transition(Command::Expire, AppointmentState::AwaitingCustomer, null, AppointmentState::Released, AppointmentReleased::class, endReason: EndReason::Unconfirmed);
        foreach (Side::awaitingStates() as $awaiting) {
            $table[] = new Transition(Command::DropReschedule, $awaiting, null, AppointmentState::Released, AppointmentReleased::class, endReason: EndReason::OriginalCancelled);
        }
        foreach ([null, Side::Tradesman] as $decider) {
            $table[] = new Transition(Command::LoseCollision, AppointmentState::AwaitingTradesman, $decider, AppointmentState::Released, AppointmentReleased::class, endReason: EndReason::LostCollision);
        }

        return $table;
    }
}
