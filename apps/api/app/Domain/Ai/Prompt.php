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
     *
     * @throws InvalidArgumentException když rozhovor porušuje tvar
     */
    public function __construct(
        public string $system,
        public array $messages,
        public string $purpose,
        public array $tools = [],
        public ?int $maxTokens = null,
    ) {
        self::assertShape($messages);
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
