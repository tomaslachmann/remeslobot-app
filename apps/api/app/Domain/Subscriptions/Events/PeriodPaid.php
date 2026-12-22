<?php

namespace App\Domain\Subscriptions\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Přijatá platba otevřela firmě předplacené období (#319): poskytovatel, zaplacené období platby,
 * stržená částka v haléřích, její měna a první a poslední den úseku, který platba koupila, ve dnech firmy. Bez osobních údajů a bez
 * platebních údajů (karty neukládáme). ID platby u poskytovatele je v idempotenčním klíči záznamu příkazu, událost
 * volný text nenese (ADR 0040).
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
            'currency' => Field::oneOf('CZK'),
            'period_start' => Field::date(),
            'period_end' => Field::date(),
            'version' => Field::integer(),
        ];
    }
}
