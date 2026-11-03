<?php

namespace App\Domain\Crystallization\Sentences;

use App\Support\Time\Timezone;
use DateTimeImmutable;

/**
 * Co pravidla nad hodnotou potřebují vědět mimo hodnotu samotnou: kdy okno diktátu běží
 * a v jakém pásmu firma žije, protože „v minulosti“ se počítá v čase firmy (návrh §3.3).
 */
final readonly class ValueContext
{
    public function __construct(public DateTimeImmutable $now, public Timezone $timezone) {}
}
