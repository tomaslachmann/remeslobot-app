<?php

namespace App\Domain\Subscriptions\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Firma dostala první upozornění na nezaplacené předplatné a běží jí lhůty (#320): den, do kterého má zaplatit, a den,
 * od kterého jinak přejde do úsporného režimu. Bez osobních a platebních údajů (ADR 0040).
 */
final class ArrearsNotified implements EventType
{
    public function name(): string
    {
        return 'subscription.arrears_notified';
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
            'due_on' => Field::date(),
            'restricted_from' => Field::date(),
            'version' => Field::integer(),
        ];
    }
}
