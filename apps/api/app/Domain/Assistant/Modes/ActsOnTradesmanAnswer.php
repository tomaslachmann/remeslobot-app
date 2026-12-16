<?php

namespace App\Domain\Assistant\Modes;

use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\CallActor;
use App\Domain\Assistant\Tools\FollowsTradesmanAnswer;

/**
 * Nepovinné rozhraní režimu (#1927, návrh v #1914): režim, jehož tah smí po odpovědi člena firmy na kartu jednat za
 * něj, stejně jako by mu to řekl v rozhovoru. Ptá se ho jen {@see CallActor} u volání nástroje se značkou
 * {@see FollowsTradesmanAnswer}; ostatní volání tahu jedná za {@see TurnMode::actor()}.
 */
interface ActsOnTradesmanAnswer extends TurnMode
{
    /**
     * Za koho jedná volání tahu `$turn`, které navazuje na odpověď na kartu `$cardId` a jedná nad zakázkou `$jobId`:
     * parťák za člena, který odpověděl, když to kód ověří, jinak `null` (volání jedná za {@see TurnMode::actor()}).
     * Bez zakázky (`$jobId` prázdné) jedná nad zákazníkem `$personId`, doklad bez zakázky (#1520). Členství neověřuje,
     * to udělá `Actions::run` (`not_a_member`).
     */
    public function answerActor(AssistantTurn $turn, string $cardId, string $jobId, ?string $personId = null): ?Actor;
}
