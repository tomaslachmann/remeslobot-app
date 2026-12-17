<?php

namespace App\Domain\Assistant\Tools\AssistantPairs;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\Persona\Pairs\AssistantPair;
use App\Domain\Conversation\Blocks\AssistantPairs\AssistantPairsBlock;
use App\Domain\Conversation\Blocks\Block;

/**
 * Čtecí nástroj `offer_assistant_pairs` (#1649, story #75 příběh 5): v rozhovoru ukáže řemeslníkovi čtyři hotové dvojice
 * jméno a hlas jako blok ({@see AssistantPairsBlock}); vybere ťuknutím, na které pak Bára zavolá
 * {@see ChooseAssistantPairTool}. Nic nezapisuje (třída rizika je čtení). Jen v rozhovoru s řemeslníkem; zákazník
 * nic nevybírá.
 */
final readonly class OfferAssistantPairsTool implements Free, TurnTool
{
    public const string NAME = 'offer_assistant_pairs';

    /** TODO(#746): text pro model bez evalu. */
    private const string DESCRIPTION = 'Ukáže řemeslníkovi k výběru čtyři hotové dvojice jméno a hlas, ze kterých si vybere, jak se budeš jmenovat a jak budeš znít. '
        .'Použij na začátku seznámení a kdykoli později, když chce jiné jméno nebo jiný hlas z nabídky. Jednou větou ho vyzvi, ať si vybere; dvojice vyjmenovávat nemusíš, uvidí je.';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, '{"type":"object","properties":{},"additionalProperties":false}');
    }

    public function riskType(): string
    {
        return self::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $pairs = array_map(fn (AssistantPair $pair): array => $pair->slot(), AssistantPair::cases());

        return SourcedResult::of(self::NAME, ['pairs' => array_map(fn (array $pair): array => ['key' => $pair['key'], 'name' => $pair['name'], 'voice' => $pair['voice'], 'description' => $pair['description']], $pairs)], new Block(AssistantPairsBlock::NAME, ['pairs' => $pairs]));
    }
}
