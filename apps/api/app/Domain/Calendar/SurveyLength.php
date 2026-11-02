<?php

namespace App\Domain\Calendar;

use InvalidArgumentException;

/** Délka zaměření je kladný počet minut. */
final readonly class SurveyLength
{
    public function __construct(public int $value)
    {
        if ($value < 1) {
            throw new InvalidArgumentException('Délka zaměření musí být kladný počet minut.');
        }
    }
}
