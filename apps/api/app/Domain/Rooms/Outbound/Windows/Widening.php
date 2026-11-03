<?php

namespace App\Domain\Rooms\Outbound\Windows;

use App\Domain\Rooms\Outbound\Questions\WithdrawalQuestion;
use App\Support\Time\WorkingHours;

/**
 * Širší okno, o které se jde řemeslníka zeptat, a otázka, která se ho na ně zeptá (jméno
 * modulu {@see WithdrawalQuestion}).
 */
final readonly class Widening
{
    public function __construct(
        public WorkingHours $window,
        public string $question,
    ) {}
}
