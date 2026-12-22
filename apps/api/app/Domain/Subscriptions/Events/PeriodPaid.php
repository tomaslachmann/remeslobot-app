<?php

namespace App\Domain\Subscriptions\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Přijatá platba otevřela firmě předplacené období (#319): poskytovatel, zaplacené období platby,
 * částka v haléřích a první a poslední den období ve dnech firmy. Bez osobních údajů a bez
 * platebních údajů (karty neukládáme).
 */
final class PeriodPaid implements EventType
{
    public function name(): string
    {
        return 'subscription.period_paid';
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
            'billing_period' => Field::code(),
            'amount' => Field::integer(),
            'period_start' => Field::date(),
            'period_end' => Field::date(),
            'version' => Field::integer(),
        ];
    }
}
