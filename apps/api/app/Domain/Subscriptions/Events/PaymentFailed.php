<?php

namespace App\Domain\Subscriptions\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Platba předplatného neprošla (#320): poskytovatel a den, od kterého firma nemá zaplaceno. Lhůty začnou až
 * upozorněním ({@see ArrearsNotified}). Bez osobních a platebních údajů (ADR 0040).
 */
final class PaymentFailed implements EventType
{
    public function name(): string
    {
        return 'subscription.payment_failed';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'subscription';
    }

    public function payload(): array
    {
        return [
            'gateway' => Field::code(),
            'unpaid_since' => Field::date(),
            'version' => Field::integer(),
        ];
    }
}
