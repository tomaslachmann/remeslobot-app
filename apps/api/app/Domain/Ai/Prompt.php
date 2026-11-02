<?php

namespace App\Domain\Ai;

/**
 * Vstup jednoho volání modelu. Nenese název modelu (ten je jen v konfiguraci)
 * ani firmu: záznam volání ji bere z `CompanyContext`.
 */
final readonly class Prompt
{
    /** Účel volání z eval sady. Jen ten smí běžet bez firmy. */
    public const string PURPOSE_EVAL = 'eval';

    /**
     * @param  list<Message>  $messages
     * @param  list<Tool>  $tools
     * @param  string  $purpose  k čemu volání slouží (např. `tah`, {@see self::PURPOSE_EVAL}), jen pro záznam volání
     * @param  int|null  $maxTokens  `null` znamená výchozí hodnotu z konfigurace
     */
    public function __construct(
        public string $system,
        public array $messages,
        public string $purpose,
        public array $tools = [],
        public ?int $maxTokens = null,
    ) {}

    /**
     * Tvar pro záznam volání.
     *
     * @return array{system: string, messages: list<array{role: string, content: list<array<string, mixed>>}>, tools: list<array{name: string, description: string, input_schema: array<string, mixed>}>, max_tokens: int|null}
     */
    public function toArray(): array
    {
        return [
            'system' => $this->system,
            'messages' => array_map(fn (Message $message) => $message->toArray(), $this->messages),
            'tools' => array_map(fn (Tool $tool) => $tool->toArray(), $this->tools),
            'max_tokens' => $this->maxTokens,
        ];
    }
}
