<?php

namespace App\Domain\Appointments;

use App\Domain\Calendar\AppointmentState;

/**
 * Strana dohody o termínu: řemeslník, nebo zákazník (CONTEXT: Termín). Domluvený je termín,
 * který potvrdily obě strany; čeká vždy na jednu z nich.
 */
enum Side: string
{
    case Tradesman = 'tradesman';
    case Customer = 'customer';

    /** Stav termínu, který čeká na tuto stranu. */
    public function awaiting(): AppointmentState
    {
        return match ($this) {
            self::Tradesman => AppointmentState::AwaitingTradesman,
            self::Customer => AppointmentState::AwaitingCustomer,
        };
    }

    /**
     * Stavy, ve kterých termín čeká na jednu ze stran.
     *
     * @return list<AppointmentState>
     */
    public static function awaitingStates(): array
    {
        return array_map(fn (self $side) => $side->awaiting(), self::cases());
    }

    public function other(): self
    {
        return match ($this) {
            self::Tradesman => self::Customer,
            self::Customer => self::Tradesman,
        };
    }
}
