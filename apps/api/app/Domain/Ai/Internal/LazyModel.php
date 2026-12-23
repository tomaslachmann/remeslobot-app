<?php

namespace App\Domain\Ai\Internal;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Model;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Thinking;
use Closure;

/**
 * Adaptér sestavený až při volání. Chybějící klíč tak selže v konkrétním volání a zaznamená se
 * jako jeho selhání; nerozbije sestavení tříd, které si model jen nechávají injektovat, ani start
 * aplikace. Neznámý ovladač a neplatné `AI_EFFORT` odmítne už start (kontrola režimů, #345):
 * schopnosti modelu ověří ovladač bez adaptéru a bez přihlašovacích údajů.
 */
final readonly class LazyModel implements Model, ObservesUsage
{
    /**
     * @param  Closure(): Driver  $driver  ovladač z konfigurace; chybná konfigurace (neznámý
     *                                     ovladač, neplatné úsilí) vyhodí `ModelFailed`
     * @param  string|null  $id  ID modelu; `null` = model z konfigurace (`ai.model`)
     */
    public function __construct(private Closure $driver, private ?string $id = null) {}

    public function reply(Prompt $prompt, ?Closure $onEvent = null): Reply
    {
        return ($this->driver)()->model($this->id)->reply($prompt, $onEvent);
    }

    public function replyWithUsage(Prompt $prompt, ?Closure $onEvent, Closure $onUsage, Closure $mayRetry): Reply
    {
        $inner = ($this->driver)()->model($this->id);

        return $inner instanceof ObservesUsage
            ? $inner->replyWithUsage($prompt, $onEvent, $onUsage, $mayRetry)
            : $inner->reply($prompt, $onEvent);
    }

    public function assertSupports(Thinking $thinking, ?Effort $effort = null): void
    {
        ($this->driver)()->assertSupports($thinking, $effort, $this->id);
    }
}
