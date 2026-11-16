<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\Proposal;

/**
 * Druh návrhu, po jehož vyřízení může zákazník zůstat bez odpovědi, kterou mu Bára slíbila (#1072): karta
 * s odpovědí neodešla, nebo řemeslník odmítl podržený termín. Zákazník pak dostane šablonu „ozve se vám
 * sám“. Jestli návrh vznikl v tahu se zákazníkem a kam šablona jde, řeší ten, kdo ji posílá.
 */
interface CustomerLeftWaitingType extends ProposalType
{
    /** Zůstal zákazník po vyřízení návrhu `$proposal` bez odpovědi, takže se mu řemeslník ozve sám? */
    public function leavesCustomerWaiting(Proposal $proposal): bool;
}
