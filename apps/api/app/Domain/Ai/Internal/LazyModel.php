<?php

namespace App\Domain\Ai\Internal;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Model;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Thinking;
use Closure;

/**
 * Adaptér sestavený až při volání. Chybná konfigurace (chybějící klíč, neznámý ovladač)
 * tak selže v konkrétním volání a zaznamená se jako jeho selhání; nerozbije sestavení
 * tříd, které si model jen nechávají injektovat.
 */
final readonly class LazyModel implements Model, ObservesUsage
{
    /**
     * @param  Closure(): Model  $resolve
     */
    public function __construct(private Closure $resolve) {}

    public function reply(Prompt $prompt, ?Closure $onEvent = null): Reply
    {
        return ($this->resolve)()->reply($prompt, $onEvent);
    }

    public function replyWithUsage(Prompt $prompt, ?Closure $onEvent, Closure $onUsage): Reply
    {
        $inner = ($this->resolve)();

        return $inner instanceof ObservesUsage
            ? $inner->replyWithUsage($prompt, $onEvent, $onUsage)
            : $inner->reply($prompt, $onEvent);
    }

    public function assertSupports(Thinking $thinking, ?Effort $effort = null): void
    {
        ($this->resolve)()->assertSupports($thinking, $effort);
    }
}
