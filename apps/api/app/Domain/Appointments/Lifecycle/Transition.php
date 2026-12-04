<?php

namespace App\Domain\Appointments\Lifecycle;

use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Events\TransitionEvent;
use App\Domain\Appointments\Side;
use App\Domain\Calendar\AppointmentState;

/**
 * Povolený přechod automatu: z jakého stavu, kterým příkazem a za kterou stranu (`null` =
 * nikdo ze stran, systém), do jakého stavu a s jakou událostí. Návrh nového času událost
 * přechodu nemá (`$event = null`), zapíše ji nový čas. `$replacement`: nový čas vznikne jako
 * nový termín a původní platí, dokud ho přesun nenahradí (rozhodnutí zakladatele 4 a 5 v #27).
 * `$timer`: časovač, který přechod naplánuje místo časovače cílového stavu (prodloužená lhůta).
 * `$eventPayload`: pole payloadu události, která určuje řádek, ne termín (domluveno mimo aplikaci, #1598); přepíše
 * výchozí hodnotu z {@see TransitionEvent::payloadOf()}.
 */
final readonly class Transition
{
    /**
     * @param  class-string<TransitionEvent>|null  $event
     * @param  array<string, mixed>  $eventPayload
     */
    public function __construct(
        public Command $command,
        public AppointmentState $from,
        public ?Side $side,
        public AppointmentState $to,
        public ?string $event = null,
        public bool $replacement = false,
        public ?EndReason $endReason = null,
        public ?string $timer = null,
        public array $eventPayload = [],
    ) {}
}
