<?php

namespace App\Domain\Appointments\Lifecycle;

use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Side;
use App\Domain\Calendar\AppointmentState;

/**
 * Povolený přechod automatu: z jakého stavu, kterým příkazem a za kterou stranu (`null` =
 * nikdo ze stran, systém), do jakého stavu. `$replacement`: nový čas vznikne jako nový termín
 * a původní platí, dokud ho přesun nenahradí (rozhodnutí zakladatele 4 a 5 v #27).
 */
final readonly class Transition
{
    public function __construct(
        public Command $command,
        public AppointmentState $from,
        public ?Side $side,
        public AppointmentState $to,
        public bool $replacement = false,
        public ?EndReason $endReason = null,
    ) {}
}
