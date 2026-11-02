<?php

namespace App\Domain\Assistant\Replies;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Tenancy\CompanyContext;

/**
 * Oznámení AI (ADR 0033, návrh §6.1 deterministické invarianty): první zpráva parťáka v kanálu
 * místnosti říká, že píše AI asistent řemeslníka. Doplňuje ho kód, ne model. Subjektem tahu je
 * místnost. „První“ se posuzuje k začátku tahu, takže obnovený tah složí stejnou zprávu.
 */
final readonly class AiDisclosure
{
    public const string TEXT = 'Dobrý den, píše vám AI asistent řemeslníka.';

    public function __construct(private RoomTimeline $timeline) {}

    public function prefixed(AssistantTurn $turn, string $channel, string $body): string
    {
        $wrote = CompanyContext::run($turn->companyId, fn () => $this->timeline->assistantWrote($turn->subjectId, $channel, $turn->startedAt));

        return $wrote ? $body : self::TEXT.' '.$body;
    }
}
