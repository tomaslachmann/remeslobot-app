<?php

namespace App\Domain\Proposals\Types;

/**
 * Odpověď řemeslníka v uloženém tvaru. Závazná odpověď (souhlas s penězi nebo s něčím
 * pro zákazníka) potřebuje podpis zařízení, když ho návrh vyžaduje.
 */
final readonly class Answer
{
    /**
     * @param  array<string, mixed>  $value
     */
    public function __construct(
        public array $value,
        public bool $binding = false,
    ) {}

    /**
     * Co řemeslník uloženou odpovědí `$answer` řekl: vybraná možnost, nebo jeho vlastní slova; jiná odpověď
     * slova nemá.
     *
     * @param  array<string, mixed>  $answer
     */
    public static function wordsOf(array $answer): ?string
    {
        $said = $answer['option'] ?? $answer['text'] ?? null;

        return is_string($said) ? $said : null;
    }

    /**
     * Jeho zprávy z tahu v rozhovoru, ve kterém ta slova řekl (#830); odpověď z karty je nemá.
     *
     * @param  array<string, mixed>  $answer
     */
    public static function messageOf(array $answer): ?string
    {
        $message = $answer['message'] ?? null;

        return is_string($message) ? $message : null;
    }
}
