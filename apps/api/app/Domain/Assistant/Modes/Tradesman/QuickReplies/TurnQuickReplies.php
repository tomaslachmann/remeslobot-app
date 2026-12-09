<?php

namespace App\Domain\Assistant\Modes\Tradesman\QuickReplies;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Canonical\UnsupportedFormatVersion;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnRestore;
use App\Domain\Assistant\Modes\Tradesman\Thinking\TurnThinking;
use App\Domain\Assistant\Tools\OfferQuickReplies\OfferQuickRepliesTool;
use App\Domain\Conversation\Kinds\QuickReplies;
use App\Domain\Proposals\TurnKey;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;

/**
 * Rychlé odpovědi, které Bára v tahu nabídla (#1816): vstup posledního volání `offer_quick_replies`, které
 * skončilo bez chyby, jak ho model poslal; skládá se z deníku tahu, takže obnovený tah dostane totéž
 * (stejně jako {@see TurnThinking}). Tvar ověří stejné pravidlo
 * jako zápis ({@see QuickReplies}); co neprojde nebo nejde přečíst, se nenabídne a odpověď tím neutrpí.
 */
final readonly class TurnQuickReplies
{
    public function __construct(private TurnJournal $journal, private TurnRestore $restore) {}

    /** @return list<string>|null `null` = tah nic nenabídl */
    public function of(AssistantTurn $turn): ?array
    {
        $offered = null;

        foreach ($this->journal->steps($turn)->toolResults() as $result) {
            if ($result->tool_name !== OfferQuickRepliesTool::NAME || $result->is_error) {
                continue;
            }
            $key = TurnKey::call($turn->id, (int) $result->reply_seq, (int) $result->tool_index);

            try {
                $call = $this->restore->callUnder($turn, $key, OfferQuickRepliesTool::NAME);
                $offered = $call === null ? $offered : QuickReplies::check($call->input['replies'] ?? null);
            } catch (Rejection|InvalidArgumentException|ModelNotFoundException|UnsupportedFormatVersion) {
                continue;
            }
        }

        return $offered;
    }
}
