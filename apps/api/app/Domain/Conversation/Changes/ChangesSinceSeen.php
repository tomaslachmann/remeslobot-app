<?php

namespace App\Domain\Conversation\Changes;

use App\Domain\Company\Company;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Seen\ConversationRead;
use App\Domain\Conversation\Things;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Support\Tenancy\UserContext;

/**
 * Změny v rozhovoru uživatele z kontextu od Minule ({@see ChangesSince}). Bez Minule (rozhovor
 * ještě nikdy neviděl) se od čeho počítat nemá, proto `null`.
 */
final readonly class ChangesSinceSeen
{
    public function __construct(private Things $things) {}

    public function find(): ?ChangesSince
    {
        $userId = UserContext::active();
        $read = ConversationRead::query()->where('user_id', $userId)->first();
        if ($read === null) {
            return null;
        }
        $new = ConversationEntry::query()->where('user_id', $userId)->where('seq', '>', $read->seen_seq);
        // Návrh, na který odkazuje víc nových záznamů, čeká jen jednou.
        $waiting = Proposal::query()->whereIn('status', ProposalStatus::open())
            ->whereIn('id', (clone $new)->whereNotNull('proposal_id')->select('proposal_id')->toBase())->count();

        return new ChangesSince(Company::current()->timezone->localDate($read->seen_at), $read->seen_seq, $this->things->count($new), $waiting);
    }
}
