<?php

namespace App\Domain\Ai;

use InvalidArgumentException;
use stdClass;

/**
 * Vstup jednoho volání modelu. Nenese název modelu (ten je jen v konfiguraci)
 * ani firmu: záznam volání ji bere z `CompanyContext`.
 *
 * Tvar rozhovoru je invariant: na každou odpověď s voláním nástrojů navazuje zpráva, která
 * obsahuje právě výsledky všech jejích volání, v jejich pořadí a bez textu. Jinak by ho
 * poskytovatel odmítl, nebo by model pracoval s výsledkem jiného volání.
 *
 * Systém je stabilní prefix (`$stablePrefix`: segmenty, které se mezi tahy nemění, každý
 * s {@see CacheLifetime}) a za ním proměnná část (`$system`). Nástroje k prefixu patří vždy
 * (mají stabilní pořadí). Kde jsou v requestu hranice cache a jak dlouho se drží, rozhoduje
 * překladač; doména jen říká, co je stabilní a jak dlouho to má smysl držet.
 */
final readonly class Prompt
{
    /** Účel volání z eval sady. Jen ten smí běžet bez firmy. */
    public const string PURPOSE_EVAL = 'eval';

    /** Účel volání v tahu parťáka. Bez záznamu volání se jeho odpověď nepoužije (obnova tahu, ADR 0041). */
    public const string PURPOSE_TURN = 'turn';

    /**
     * @param  list<Message>  $messages
     * @param  list<Tool>  $tools
     * @param  string  $purpose  k čemu volání slouží (např. {@see self::PURPOSE_TURN}, {@see self::PURPOSE_EVAL}), pro záznam volání
     * @param  int|null  $maxTokens  `null` znamená výchozí hodnotu z konfigurace
     * @param  OutputSchema|null  $outputSchema  model odpoví JSON objektem podle schématu
     * @param  Effort|null  $effort  `null` znamená výchozí hodnotu z konfigurace (`AI_EFFORT`), jinak modelu
     * @param  bool  $parallelToolCalls  smí model v jedné odpovědi volat víc nástrojů
     * @param  list<PrefixSegment>  $stablePrefix  segmenty systému před `$system`, neměnné napříč tahy
     * @param  ToolUse  $toolUse  smí model volat nástroje z `$tools`
     * @param  string|null  $mode  režim tahu (`tradesman`, `watcher` …; hodnotu dává modul režimu) pro rozpad útraty firmy;
     *                             `null`, když volání samo není tahem (i volání stranou uvnitř tahu, např. kontrola
     *                             tvrzení): útrata pak jde pod svůj účel
     * @param  stdClass|null  $annotations  metadata volajícího pro obnovu, překladače je neposílají modelu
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
        public ToolUse $toolUse = ToolUse::Auto,
        public ?string $mode = null,
        public ?stdClass $annotations = null,
    ) {
        self::assertShape($messages);
    }

    /**
     * Týž prompt s daným úsilím.
     */
    public function withEffort(Effort $effort): self
    {
        return $this->copy(effort: $effort);
    }

    /**
     * Týž prompt s dalšími zprávami na konci rozhovoru (tah pokračuje po výsledcích nástrojů).
     *
     * @throws InvalidArgumentException když by rozhovor porušil tvar
     */
    public function followedBy(Message ...$messages): self
    {
        return $this->copy(messages: [...$this->messages, ...array_values($messages)]);
    }

    /**
     * Týž rozhovor s odpovědí podle schématu a bez volání nástrojů: vynucená odpověď na konci tahu, když
     * strukturu nejde vynutit volbou nástroje (návrh §1.3). Nástroje v requestu zůstanou, protože historie
     * s jejich voláním bez definic neplatí. Jsou bez strict: rozpočet schémat requestu je pak jen schéma
     * odpovědi ({@see SchemaBudget}), za cenu toho, že se prefix cache nástrojů netrefí.
     */
    public function answering(OutputSchema $schema): self
    {
        return $this->copy(
            tools: array_map(fn (Tool $tool) => new Tool($tool->name, $tool->description, $tool->parametersSchema), $this->tools),
            outputSchema: $schema,
            toolUse: ToolUse::None,
        );
    }

    /**
     * Kopie s jinými poli; co se nepředá, zůstane.
     *
     * @param  list<Message>|null  $messages
     * @param  list<Tool>|null  $tools
     */
    private function copy(?array $messages = null, ?array $tools = null, ?OutputSchema $outputSchema = null, ?Effort $effort = null, ?ToolUse $toolUse = null): self
    {
        return new self(
            system: $this->system,
            messages: $messages ?? $this->messages,
            purpose: $this->purpose,
            tools: $tools ?? $this->tools,
            maxTokens: $this->maxTokens,
            outputSchema: $outputSchema ?? $this->outputSchema,
            effort: $effort ?? $this->effort,
            thinking: $this->thinking,
            parallelToolCalls: $this->parallelToolCalls,
            stablePrefix: $this->stablePrefix,
            toolUse: $toolUse ?? $this->toolUse,
            mode: $this->mode,
            annotations: $this->annotations,
        );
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
