<?php

namespace App\Domain\Calendar;

/** Stavy termínu z datového modelu 9.1. */
enum AppointmentState: string
{
    case AwaitingTradesman = 'awaiting_tradesman';
    case AwaitingCustomer = 'awaiting_customer';
    case Agreed = 'agreed';
    case Released = 'released';
    case Cancelled = 'cancelled';

    public function occupiesTime(): bool
    {
        return in_array($this, [self::AwaitingTradesman, self::AwaitingCustomer, self::Agreed], true);
    }
}
