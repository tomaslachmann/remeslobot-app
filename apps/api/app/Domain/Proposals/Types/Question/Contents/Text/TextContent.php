<?php

namespace App\Domain\Proposals\Types\Question\Contents\Text;

use App\Domain\Actions\PayloadFields;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\QuestionContentModule;

/**
 * Otázka větou parťáka: `{"kind": "text", "text": …, "options"?: […]}`. Řemeslník vybere
 * jednu z nabídnutých možností, nebo odpoví vlastními slovy.
 */
final readonly class TextContent extends QuestionContentModule
{
    public const string NAME = 'text';

    public function name(): string
    {
        return self::NAME;
    }

    protected function shape(): array
    {
        return PayloadSchema::object(
            ['kind' => PayloadSchema::names($this->name()), 'text' => PayloadSchema::TEXT],
            ['options' => PayloadSchema::listOf(PayloadSchema::TEXT)],
        );
    }

    public function validate(array $payload, string $code): void
    {
        PayloadSchema::only($payload, $this->shape(), $code);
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

    /**
     * Odpověď kód neprovede: v rozhovoru ji parťák dostane jako řemeslníkovu zprávu ({@see self::spokenQuestion()}),
     * vybranou možnost na otázku z `ask_tradesman` předá zákazníkovi ({@see self::relaysAnswer()}).
     *
     * TODO(#216): pokračování tahu po odpovědi vlastními slovy na otázku z `ask_tradesman`;
     * zákazník slyšel „napíšu mu to“, ale tahle odpověď k němu dnes nedojde.
     */
    public function command(array $payload, array $answer): null
    {
        return null;
    }

    /**
     * Otázka z `ask_tradesman` nese, co zákazník chce a na co čeká, takže zálohu předání nahrazuje
     * (#345 S3 „otázka z nástroje nahrazuje předání“, Q2). V rozhovoru s řemeslníkem ji stejně
     * nahrazuje otázka z `ask_for_decision`.
     */
    public function replacesHandoff(): bool
    {
        return true;
    }

    public function supersedable(): bool
    {
        return true;
    }

    /**
     * Rychlé tlačítko je odpověď, kterou chce zákazník slyšet (zakladatel 9. 11. 2026: „Bára to předá
     * sama (Recommended)“, #810). Rozhodnutí se týká jen tlačítek; vlastní slova na kartě nepředává.
     */
    public function relaysAnswer(array $answer): bool
    {
        return is_string($answer['option'] ?? null);
    }

    /** Zeptala se ho a čeká: odpověď tlačítkem je totéž co odeslaný text (zakladatel 8. 11. 2026, #703). */
    public function spokenQuestion(array $payload): ?string
    {
        $text = $payload['text'] ?? null;

        return is_string($text) ? $text : null;
    }
}
