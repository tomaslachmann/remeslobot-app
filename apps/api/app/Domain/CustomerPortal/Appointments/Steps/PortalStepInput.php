<?php

namespace App\Domain\CustomerPortal\Appointments\Steps;

use App\Support\Time\TimeRange;

/**
 * Co krok dostane z formuláře: klíč idempotence, verzi termínu z vykreslené stránky a vybraný čas
 * (`null` = formulář čas nenese).
 */
final readonly class PortalStepInput
{
    public function __construct(
        public string $key,
        public int $version,
        public ?TimeRange $during,
    ) {}
}
