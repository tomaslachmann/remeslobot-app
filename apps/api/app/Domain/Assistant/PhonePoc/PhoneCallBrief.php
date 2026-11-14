<?php

namespace App\Domain\Assistant\PhonePoc;

use App\Domain\Ai\PrefixSegment;
use App\Domain\Ai\Tool;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Support\Tenancy\CompanyContext;

/**
 * Spike #1006 (dočasné): co hlasová vrstva dostane na začátku hovoru, aby Realtime přemýšlel nad našimi
 * daty. Vrstvy kontextu tahu režimu `customer` ({@see TurnContext}: ústava, instrukce režimu, firma se
 * scénářem, paměť, místnost volajícího) jako text instrukcí a definice nástrojů režimu bez nástrojů psané
 * odpovědi ({@see PhonePocSettings}): v hovoru mluví Realtime sám a větu hlídá kontrola hlasové vrstvy.
 */
final readonly class PhoneCallBrief
{
    public function __construct(private TurnContext $context) {}

    /**
     * @return array{instructions: string, tools: list<array{name: string, description: string, parameters: mixed}>}
     */
    public function of(AssistantTurn $turn, TurnSubject $subject, TurnInputs $inputs, PhonePocSettings $settings): array
    {
        $prompt = CompanyContext::run($turn->companyId, fn () => $this->context->build($turn, $subject, $inputs));
        $layers = [...array_map(fn (PrefixSegment $segment) => $segment->text, $prompt->stablePrefix), $prompt->system];

        return [
            'instructions' => implode("\n\n", $layers),
            'tools' => array_values(array_map(
                fn (Tool $tool) => ['name' => $tool->name, 'description' => $tool->description, 'parameters' => json_decode($tool->parametersSchema, false, 64, JSON_THROW_ON_ERROR)],
                array_filter($prompt->tools, fn (Tool $tool) => $settings->offers($tool->name)),
            )),
        ];
    }
}
