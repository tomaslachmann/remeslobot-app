<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Approval\Agreements\AgreementChoice;
use App\Domain\Rules\Preview\CrossingDecision;

/**
 * Druh návrhu, jehož karta může nést dohody (#2538). Co karta řekne, se počítá podle dnešních dohod, výběru a odpovědí na střety.
 *
 * @phpstan-import-type View from AgreementChoice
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
