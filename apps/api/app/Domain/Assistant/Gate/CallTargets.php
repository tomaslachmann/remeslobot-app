<?php

namespace App\Domain\Assistant\Gate;

use App\Domain\Actions\Targets\Certainty;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\HasCallTargets;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;

/**
 * Účinek a cíle volání nástroje pro rozhodnutí dohod (ADR 0051). Jediné místo, kde se skládají: krok třídy rizika,
 * tvrzení odpovědi i oznámení po úkonu tak rozhodují nad týmiž cíli.
 */
final readonly class CallTargets
{
    /** @param  list<Target>  $targets */
    private function __construct(public array $targets, public Effect $effect) {}

    /**
     * Cíle volání: ty, které nástroj řekne sám ({@see HasCallTargets}), jinak {@see self::concerning()} zákazníka
     * `$personId`, v jehož rozsahu brána rozhoduje ({@see GateCall::person()}).
     */
    public static function of(TurnTool $tool, ToolCall $call, AssistantTurn $turn, ?string $personId): self
    {
        return $tool instanceof HasCallTargets ? new self($tool->callTargets($call, $turn), $tool->effect()) : self::concerning($personId);
    }

    /** Úkon na zakázce `$jobId`, kterou řekl záznam, ne model. */
    public static function onJob(string $jobId): self
    {
        return new self([new Target(Job::ref($jobId), Relation::Subject)], Effect::Internal);
    }

    /**
     * Úkon se týká něčeho u zákazníka `$personId` a čeho přesně, se neví: ID záznamu, které poslal model, jisté není.
     * Bez zákazníka se týká jen firmy.
     */
    public static function concerning(?string $personId): self
    {
        return new self($personId === null ? [] : [new Target(Person::ref($personId), Relation::Subject, Certainty::Within)], Effect::Internal);
    }
}
