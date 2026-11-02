<?php

namespace App\Domain\Ai;

use InvalidArgumentException;

/**
 * Vstup jednoho volání modelu. Nenese název modelu (ten je jen v konfiguraci)
 * ani firmu: záznam volání ji bere z `CompanyContext`.
 *
 * Tvar rozhovoru je invariant: na každou odpověď s voláním nástrojů navazuje zpráva, která
 * obsahuje právě výsledky všech jejích volání, v jejich pořadí a bez textu. Jinak by ho
 * poskytovatel odmítl, nebo by model pracoval s výsledkem jiného volání.
 *
 * Systém je stabilní prefix (`$stablePrefix`: segmenty, které se mezi tahy nemění) a za ním
 * proměnná část (`$system`). Nástroje k prefixu patří vždy (mají stabilní pořadí). Jak se prefix
 * cachuje (breakpointy, TTL, klíč cache), rozhoduje překladač; doména jen říká, co je stabilní.
 */
final readonly class Prompt
{
    /** Účel volání z eval sady. Jen ten smí běžet bez firmy. */
    public const string PURPOSE_EVAL = 'eval';

    /** Účel volání v tahu parťáka. Bez záznamu volání se jeho odpověď nepoužije (obnova tahu, ADR 0041). */
    public const string PURPOSE_TURN = 'tah';

    /**
     * @param  list<Message>  $messages
     * @param  list<Tool>  $tools
     * @param  string  $purpose  k čemu volání slouží (např. {@see self::PURPOSE_TURN}, {@see self::PURPOSE_EVAL}), pro záznam volání
     * @param  int|null  $maxTokens  `null` znamená výchozí hodnotu z konfigurace
     * @param  OutputSchema|null  $outputSchema  model odpoví JSON objektem podle schématu
     * @param  Effort|null  $effort  `null` znamená výchozí hodnotu z konfigurace (`AI_EFFORT`), jinak modelu
     * @param  bool  $parallelToolCalls  smí model v jedné odpovědi volat víc nástrojů
     * @param  list<string>  $stablePrefix  neprázdné segmenty systému před `$system`, neměnné napříč tahy
     *
     * @throws InvalidArgumentException když rozhovor porušuje tvar nebo je segment prefixu prázdný
     */
    public function __construct(
        public string $system,
        public array $messages,
        public string $purpose,
        public array $tools = [],
        public ?int $maxTokens = null,
        public ?OutputSchema $outputSchema = null,
        public ?Effort $effort = null,
        public Thinking $thinking = Thinking::Adaptive,
        public bool $parallelToolCalls = true,
        public array $stablePrefix = [],
    ) {
        self::assertShape($messages);

        if (in_array('', $stablePrefix, true)) {
            throw new InvalidArgumentException('Segment stabilního prefixu nesmí být prázdný.');
        }
    }

    /**
     * Týž prompt s daným úsilím.
     */
    public function withEffort(Effort $effort): self
    {
        return new self(
            $this->system,
            $this->messages,
            $this->purpose,
            $this->tools,
            $this->maxTokens,
            $this->outputSchema,
            $effort,
            $this->thinking,
            $this->parallelToolCalls,
            $this->stablePrefix,
        );
    }

    /**
     * Je v promptu nástroj, který poskytovatel volá jen se vstupem podle schématu?
     */
    public function hasStrictTool(): bool
    {
        return array_filter($this->tools, fn (Tool $tool) => $tool->strict) !== [];
    }

    /**
     * @param  list<Message>  $messages
     */
    private static function assertShape(array $messages): void
    {
        /** @var list<string>|null $awaited id volání předchozí odpovědi, na která se čeká */
        $awaited = null;

        foreach ($messages as $position => $message) {
            $results = array_values(array_filter($message->content, fn (Block $block) => $block instanceof ToolResult));

            if ($awaited !== null) {
                $answered = array_map(fn (ToolResult $result) => $result->toolCallId, $results);

                if (count($results) !== count($message->content) || $answered !== $awaited) {
                    throw new InvalidArgumentException(sprintf(
                        'Zpráva %d musí obsahovat právě výsledky volání %s v tomto pořadí a nic jiného.',
                        $position,
                        implode(', ', $awaited),
                    ));
                }

                $awaited = null;

                continue;
            }

            if ($results !== []) {
                throw new InvalidArgumentException("Zpráva {$position} má výsledky nástrojů, ale předchozí odpověď žádné nástroje nevolala.");
            }

            $calls = $message->toolCallIds();
            $awaited = $calls === [] ? null : $calls;
        }

        if ($awaited !== null) {
            throw new InvalidArgumentException('Rozhovor končí voláním nástrojů bez výsledků.');
        }
    }
}
