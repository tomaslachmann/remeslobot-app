<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Internal\CallActor;
use App\Domain\Assistant\Modes\ActsOnTradesmanAnswer;

/**
 * Značka nástroje, jehož volání může navazovat na odpověď člena firmy na kartu parťáka (#1927, návrh v #1914): volání
 * řekne, na kterou kartu a kterou zakázku navazuje. Je to jen tvrzení modelu; jestli odpověď opravdu je pokyn člena
 * pro tenhle tah a tuhle zakázku, ověří kód režimu ({@see ActsOnTradesmanAnswer}) a teprve pak volání jedná za toho,
 * kdo odpověděl ({@see CallActor}). Neověřené volání jedná jako ostatní volání tahu.
 *
 * Ověřené volání jedná za člena, ale s ním nemluví: nástroj se značkou nesmí volat nic, co podle `actsForUser()` pozná
 * rozhovor (paměť o řemeslníkovi, kalendář řemeslníka, úpravy zadání), jinak hranice #1221 padne. A `answerRef()` musí
 * vracet tutéž zakázku, do které provedení zapíše; jádro to vynutit neumí.
 */
interface FollowsTradesmanAnswer extends TurnTool
{
    /**
     * Karta, na jejíž odpověď volání navazuje, a zakázka, nad kterou jedná, z argumentů volání; `null` = nenavazuje.
     * Doklad bez zakázky (ADR 0002, #1520): `jobId` je prázdné a `personId` je zákazník, nad jehož místností se ptala.
     *
     * @return array{cardId: string, jobId: string, personId?: string}|null
     */
    public function answerRef(ToolCall $call): ?array;
}
