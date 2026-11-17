<?php

namespace App\Domain\Assistant;

use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Lhůta opakování jobu tahu ({@see RunAssistantTurn::RETRY_MINUTES}) počítaná od chvíle, kdy job začne
 * platit, ne od odeslání (#1093). Fronta `retryUntil()` vyhodnotí při odeslání a uloží do payloadu, takže
 * zpožděné kolo řetězu selhání ({@see RecoverAssistantTurn::delayAfter()}) by jinak propadlo dřív, než ho
 * worker vezme, a řetěz by skončil bez stopy. Sdílí ho {@see RunAssistantTurn}, {@see RecoverAssistantTurn}
 * a {@see RunFollowUpTurn}; zpoždění bere z `Queueable::$delay`.
 */
trait RetriesAfterDelay
{
    public function retryUntil(): DateTimeInterface
    {
        // `availableAt()` z `InteractsWithTime` (přes `Queueable`) převede zpoždění všech tvarů, jak ho bere fronta.
        $availableAt = $this->availableAt(is_array($this->delay) ? 0 : $this->delay ?? 0);

        return CarbonImmutable::createFromTimestamp($availableAt)->addMinutes(RunAssistantTurn::RETRY_MINUTES);
    }
}
