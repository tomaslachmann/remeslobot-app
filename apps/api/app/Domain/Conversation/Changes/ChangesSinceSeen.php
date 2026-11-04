<?php

namespace App\Domain\Conversation\Changes;

use App\Domain\Company\Company;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Seen\ConversationRead;
use App\Domain\Conversation\Things\Things;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Support\Tenancy\UserContext;
use App\Support\Time\LocalDate;

/**
 * Změny v rozhovoru uživatele z kontextu ({@see ChangesSince}): věci po Minule, bez Minule věci
 * dneška od začátku dne. Na řemeslníka čekají všechny otevřené návrhy z jeho rozhovoru, i ty
 * starší než Minule (zakladatel 4. 11. 2026 v #220).
 */
final readonly class ChangesSinceSeen
{
    public function __construct(private Things $things) {}

    /** `$today` je dnešek firmy. */
    public function find(LocalDate $today): ChangesSince
    {
        $userId = UserContext::active();
        $conversation = ConversationEntry::query()->where('user_id', $userId);
        // Návrh, na který odkazuje víc záznamů, čeká jen jednou.
        $waiting = Proposal::query()->whereIn('status', ProposalStatus::open())
            ->whereIn('id', (clone $conversation)->whereNotNull('proposal_id')->select('proposal_id')->toBase())->count();
        $read = ConversationRead::query()->where('user_id', $userId)->first();

        if ($read === null) {
            $things = $this->things->count((clone $conversation)->where('local_date', (string) $today));

            return new ChangesSince(null, null, $things, $waiting, $waiting > 0 || $this->things->only(clone $conversation)->exists());
        }

        return new ChangesSince(
            Company::current()->timezone->localDate($read->seen_at),
            $read->seen_seq,
            $this->things->count((clone $conversation)->where('seq', '>', $read->seen_seq)),
            $waiting,
        );
    }
}
