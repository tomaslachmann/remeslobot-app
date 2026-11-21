<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\Events\ProposalSettled;

/**
 * Druh návrhu, jehož odpověď je pro myšlení nová informace (#1178; rozhodnutí orchestrátora 17. 11. 2026
 * v #1158): Bára se ptala, protože odpověď potřebuje k dalšímu kroku. Odpověď na kartu tohoto druhu, kterou
 * založil myslící tah, proto založí podnět ({@see ProposalSettled}). Oznámení ho nemá: potvrzení nenese nic
 * nového a každé by stálo volání modelu. Jádro se podle druhu nevětví, jen se ptá na tohle rozhraní.
 */
interface AnswerCuesThinkingType extends ProposalType {}
