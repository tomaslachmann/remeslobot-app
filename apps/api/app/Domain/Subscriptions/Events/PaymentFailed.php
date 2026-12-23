<?php

namespace App\Domain\Subscriptions\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Platba předplatného neprošla a firmě začínají lhůty (#320): poskytovatel, den, do kterého má zaplatit, a den, od
 * kterého jinak přejde do úsporného režimu. Bez osobních a platebních údajů (ADR 0040).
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
            'due_on' => Field::date(),
            'restricted_from' => Field::date(),
            'version' => Field::integer(),
        ];
    }
}
