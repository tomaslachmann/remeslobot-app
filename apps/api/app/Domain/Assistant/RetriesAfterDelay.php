<?php

namespace App\Domain\Assistant;

use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use Carbon\CarbonImmutable;
use DateInterval;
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
        $now = CarbonImmutable::now();
        $delay = $this->delay;
        $start = match (true) {
            $delay instanceof DateTimeInterface => CarbonImmutable::instance($delay),
            $delay instanceof DateInterval => $now->add($delay),
            is_int($delay) => $now->addSeconds($delay),
            default => $now,
        };

        return $start->addMinutes(RunAssistantTurn::RETRY_MINUTES);
    }
}
