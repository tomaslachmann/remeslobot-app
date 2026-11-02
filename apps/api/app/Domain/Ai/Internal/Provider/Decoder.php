<?php

namespace App\Domain\Ai\Internal\Provider;

use App\Domain\Ai\Internal\Transport\SseEvent;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Reply;

/**
 * Čte stream jednoho volání ve tvaru API a skládá z něj odpověď v kanonickém formátu.
 */
interface Decoder
{
    /**
     * @throws ModelFailed když poskytovatel ve streamu ohlásí chybu
     */
    public function add(SseEvent $event): void;

    /**
     * Celá odpověď po konci streamu.
     *
     * @throws ModelFailed když stream skončil dřív, než poskytovatel řekl proč
     */
    public function finish(): Reply;
}
