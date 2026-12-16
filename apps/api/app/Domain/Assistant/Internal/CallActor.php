<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Actions\Actor;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\ActsOnTradesmanAnswer;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Tools\FollowsTradesmanAnswer;
use App\Domain\Assistant\Tools\TurnTool;

/**
 * Za koho jedná jedno volání nástroje (#1927, návrh v #1914): jediné místo, kde se to určuje, pro krok třídy rizika brány
 * i pro provedení ({@see ToolCalls}), ať brána rozhoduje za téhož aktéra, za kterého se jedná.
 *
 * Výchozí je aktér režimu ({@see TurnMode::actor()}). Jinak jen volání nástroje se značkou {@see FollowsTradesmanAnswer}
 * v režimu, který umí jednat po odpovědi člena ({@see ActsOnTradesmanAnswer}), a jen když to režim kódem ověří. Aktér se
 * počítá pro každé volání zvlášť z jeho argumentů, takže na jiné volání téhož tahu neprosákne. Jádro se podle režimu
 * ani nástroje nevětví, jen se ptá na rozhraní.
 */
final readonly class CallActor
{
    public function of(TurnMode $mode, AssistantTurn $turn, ?TurnTool $tool, ToolCall $call): Actor
    {
        $ref = $tool instanceof FollowsTradesmanAnswer && $mode instanceof ActsOnTradesmanAnswer ? $tool->answerRef($call) : null;
        $answerer = $ref === null ? null : $mode->answerActor($turn, $ref['cardId'], $ref['jobId'], $ref['personId'] ?? null);

        return $answerer ?? $mode->actor($turn);
    }
}
