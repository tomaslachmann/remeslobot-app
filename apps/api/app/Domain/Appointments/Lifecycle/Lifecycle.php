<?php

namespace App\Domain\Appointments\Lifecycle;

use App\Domain\Actions\Rejection;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Side;
use App\Domain\Calendar\AppointmentState;

/**
 * Stavový automat termínu (datový model §9.1, rozhodnutí zakladatele v #27). Jediné místo,
 * které podle stavu a strany rozhoduje, co příkaz udělá; akce se podle aktéra nevětví.
 *
 * - Potvrdit smí strana, na kterou termín čeká; tím je domluvený.
 * - Navrhnout jiný čas smí kterákoli strana: termín pak čeká na druhou stranu. U domluveného
 *   termínu vznikne nový termín a původní zůstane domluvený, dokud druhá strana přesun nepotvrdí.
 * - Odmítnout smí strana, na kterou termín čeká; řemeslník smí uvolnit termín čekající na
 *   zákazníka (odpověď „Uvolnit“). Obojí termín uvolní.
 * - Domluvený termín smí zrušit kterákoli strana.
 * - Termín čekající na řemeslníka po lhůtě uvolní systém. Termín čekající na zákazníka se po
 *   lhůtě sám neuvolní (rozhodnutí 6), to řeší časovač otázkou řemeslníkovi.
 */
final class Lifecycle
{
    public static function transition(Command $command, AppointmentState $from, ?Side $side): Transition
    {
        foreach (self::table() as $transition) {
            if ($transition->command === $command && $transition->from === $from && $transition->side === $side) {
                return $transition;
            }
        }

        throw new Rejection('transition_not_allowed', 'Tenhle krok termín v tomto stavu nedovolí.', [
            'command' => $command->value,
            'state' => $from->value,
        ]);
    }

    /** @return list<Transition> */
    private static function table(): array
    {
        $table = [new Transition(Command::Expire, AppointmentState::AwaitingTradesman, null, AppointmentState::Released, endReason: EndReason::Expired)];

        foreach (Side::cases() as $side) {
            $awaited = $side->awaiting();
            $other = $side->other()->awaiting();
            $table[] = new Transition(Command::Confirm, $awaited, $side, AppointmentState::Agreed);
            $table[] = new Transition(Command::Decline, $awaited, $side, AppointmentState::Released, endReason: EndReason::Declined);
            $table[] = new Transition(Command::Propose, $awaited, $side, $other);
            $table[] = new Transition(Command::Propose, $other, $side, $other);
            $table[] = new Transition(Command::Propose, AppointmentState::Agreed, $side, $other, replacement: true);
            $table[] = new Transition(Command::Cancel, AppointmentState::Agreed, $side, AppointmentState::Cancelled, endReason: EndReason::Cancelled);
        }
        $table[] = new Transition(Command::Release, AppointmentState::AwaitingCustomer, Side::Tradesman, AppointmentState::Released, endReason: EndReason::Released);

        return $table;
    }
}
