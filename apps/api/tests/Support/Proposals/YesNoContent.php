<?php

namespace Tests\Support\Proposals;

use App\Domain\Proposals\Types\PayloadFields;
use App\Domain\Proposals\Types\Question\QuestionContent;

/**
 * Obsah otázky registrovaný jen v testu: `{"kind": "test_yes_no", "text": …}` s pevnými
 * možnostmi „ano“ a „ne“. Druh otázky ho obslouží bez jediné změny.
 */
final readonly class YesNoContent implements QuestionContent
{
    public function name(): string
    {
        return 'test_yes_no';
    }

    public function validate(array $payload, string $code): void
    {
        PayloadFields::only($payload, ['kind', 'text'], [], $code);
        PayloadFields::text($payload, 'text', $code);
    }

    public function options(array $payload): array
    {
        return ['ano', 'ne'];
    }

    public function command(array $payload, array $answer): null
    {
        return null;
    }
}
