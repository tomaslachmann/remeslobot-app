<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics;

use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\HandoffClaim;

/**
 * Téma předání, jehož otázka potřebuje vědět, o kterého zákazníka jde (#1522: platba hledá jeho nezaplacenou
 * fakturu). Zákazníka dá scénář tahu, nikdy tvrzení modelu ({@see HandoffClaim::support()}). Tvrzení se podle tématu
 * nevětví, jen se zeptá, jestli téma tohle umí.
 */
interface CustomerTopic extends HandoffTopic
{
    /**
     * Pole navíc pro otázku předání z dat zákazníka `$customerId`. Čte ve firmě tahu.
     *
     * @return array<string, mixed>
     */
    public function customerFields(string $customerId): array;
}
