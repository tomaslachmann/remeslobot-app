<?php

namespace App\Domain\Proposals\Types\Question\Contents\Text;

use App\Domain\Actions\PayloadFields;
use App\Domain\Proposals\Types\Question\QuestionContent;

/**
 * Otázka větou parťáka: `{"kind": "text", "text": …, "options"?: […]}`. Řemeslník vybere
 * jednu z nabídnutých možností, nebo odpoví vlastními slovy.
 */
final readonly class TextContent implements QuestionContent
{
    public const string NAME = 'text';

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $payload, string $code): void
    {
        PayloadFields::only($payload, ['kind', 'text'], ['options'], $code);
        PayloadFields::text($payload, 'text', $code);

        if (array_key_exists('options', $payload)) {
            PayloadFields::texts($payload, 'options', $code);
        }
    }

    public function options(array $payload): array
    {
        /** @var list<string> */
        return $payload['options'] ?? [];
    }

    public function command(array $payload, array $answer): null
    {
        return null;
    }
}
