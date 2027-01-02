<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\Proposal;
use App\Domain\Rules\Preview\CrossingDecision;

/**
 * Druh návrhu, jehož karta může nést dohody (#2538). Co karta řekne, se počítá podle dnešních dohod, výběru a odpovědí na střety.
 *
 * @phpstan-type View array{text: string, parts: list<array{says: string, details: list<string>, holds: bool}>, notes: list<string>, crossings: list<array{between: array{string, string}, question: string, decision: 'act'|'ask'|null}>, basis: string}
 */
interface ShowsAgreements extends ProposalType
{
    /**
     * Karta dohod po dosavadním výběru `$chosen` (`null` = všechny) a odpovědích `$decisions`; `null`, když dohody nenese
     * nebo je dnes složit nejde. Ve firmě z kontextu, nic se nezapíše.
     *
     * @param  list<int>|null  $chosen
     * @param  list<CrossingDecision>  $decisions
     * @return View|null
     */
    public function agreements(Proposal $proposal, ?array $chosen = null, array $decisions = []): ?array;
}
