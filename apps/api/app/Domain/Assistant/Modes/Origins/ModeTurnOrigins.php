<?php

namespace App\Domain\Assistant\Modes\Origins;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Rooms\InitiatedBy;
use Illuminate\Support\Str;

/**
 * Původ návrhu podle režimu tahu, který ho založil ({@see TurnMode::proposalOrigin()}), režim
 * tahu pro podnět po předání a vlastník rozhovoru tahu. Čte `assistant_turns` hlavním spojením pod
 * RLS firmy z kontextu (provedení návrhu, konzumenti podnětů a záznamů rozhovoru).
 */
final readonly class ModeTurnOrigins implements TurnOrigins
{
    public function __construct(private TurnModes $modes) {}

    public function allowed(string $turnId): ?InitiatedBy
    {
        $mode = Str::isUuid($turnId) ? TurnRecord::query()->whereKey($turnId)->value('mode') : null;

        return is_string($mode) ? $this->modes->find($mode)?->proposalOrigin() : null;
    }

    public function fromCustomer(string $turnId): bool
    {
        // Model režim přetypuje na AssistantMode (cast), proto se porovnává s případem výčtu.
        return Str::isUuid($turnId) && TurnRecord::query()->whereKey($turnId)->value('mode') === AssistantMode::Customer;
    }

    public function conversationOwner(string $turnId): ?string
    {
        $owner = Str::isUuid($turnId)
            ? TurnRecord::query()->whereKey($turnId)->where('mode', AssistantMode::Tradesman->value)->where('subject_type', ConversationTurnSubject::NAME)->value('subject_id')
            : null;

        return is_string($owner) ? strtolower($owner) : null;
    }
}
