<?php

namespace Tests\Support\Proposals;

use App\Domain\Actions\PayloadFields;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\QuestionContentModule;

/**
 * Obsah otázky registrovaný jen v testu: `{"kind": "test_yes_no", "text": …}` s pevnými
 * možnostmi „ano“ a „ne“. Druh otázky ho obslouží bez jediné změny.
 */
final readonly class YesNoContent extends QuestionContentModule
{
    public function name(): string
    {
        return 'test_yes_no';
    }

    public function validate(array $payload, string $code): void
    {
        PayloadSchema::only($payload, json_decode($this->payloadSchema(), true, flags: JSON_THROW_ON_ERROR), $code);
        PayloadFields::text($payload, 'text', $code);
    }

    public function payloadSchema(): string
    {
        return PayloadSchema::json(PayloadSchema::object(['kind' => PayloadSchema::names($this->name()), 'text' => PayloadSchema::TEXT]));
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
