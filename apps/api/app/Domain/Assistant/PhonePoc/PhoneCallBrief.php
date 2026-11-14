<?php

namespace App\Domain\Assistant\PhonePoc;

use App\Domain\Ai\PrefixSegment;
use App\Domain\Ai\Tool;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Support\Tenancy\CompanyContext;

/**
 * Spike #1006 (dočasné): co hlasová vrstva dostane na začátku hovoru, aby Realtime přemýšlel nad našimi
 * daty. Vrstvy kontextu tahu režimu `customer` ({@see TurnContext}: ústava, instrukce režimu, firma se
 * scénářem, paměť, místnost volajícího) jako text instrukcí a definice nástrojů režimu bez nástroje na
 * odpověď: v hovoru mluví Realtime sám a větu hlídá kontrola hlasové vrstvy, ne `reply_customer`.
 */
final readonly class PhoneCallBrief
{
    /** Nástroje, kterými psaný tah odpovídá nebo mlčí; hovor je nemá. */
    private const array WRITTEN_ONLY = ['reply_customer', 'skip_customer_reply'];

    public function __construct(private TurnContext $context, private TurnModes $modes) {}

    /**
     * @return array{instructions: string, tools: list<array{name: string, description: string, parameters: mixed}>}
     */
    public function of(AssistantTurn $turn, TurnSubject $subject, TurnInputs $inputs): array
    {
        $prompt = CompanyContext::run($turn->companyId, fn () => $this->context->build($turn, $subject, $inputs));
        $layers = [...array_map(fn (PrefixSegment $segment) => $segment->text, $prompt->stablePrefix), $prompt->system];

        return [
            'instructions' => implode("\n\n", $layers),
            'tools' => array_values(array_map(
                fn (Tool $tool) => ['name' => $tool->name, 'description' => $tool->description, 'parameters' => json_decode($tool->parametersSchema, false, 64, JSON_THROW_ON_ERROR)],
                array_filter($prompt->tools, fn (Tool $tool) => $this->offered($tool->name)),
            )),
        ];
    }

    public function offered(string $tool): bool
    {
        return ! in_array($tool, self::WRITTEN_ONLY, true);
    }
}
