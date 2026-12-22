<?php

namespace App\Domain\Ai\Internal;

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Usage;
use Closure;

/** Interní průběžná kanonická spotřeba; nenahrazuje události pro volajícího. */
interface ObservesUsage
{
    /**
     * @param  Closure(Usage): void  $onUsage  spotřeba celého volání včetně přerušených pokusů
     * @param  Closure(): bool  $mayRetry  smí se přerušený pokus zahodit a volání zopakovat? `false`,
     *                                     když z pokusu už něco odešlo dál a nejde to vzít zpět
     */
    public function replyWithUsage(Prompt $prompt, ?Closure $onEvent, Closure $onUsage, Closure $mayRetry): Reply;
}
