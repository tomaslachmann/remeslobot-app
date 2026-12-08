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

    /** Odpověděl na kartě sám (ťuknutím nebo slovy do karty). */
    public const string VIA_CARD = 'card';

    /** Odpověď za něj zapsala Bára podle jeho zpráv v rozhovoru (`answer_card`, `close_handoff`). */
    public const string VIA_CONVERSATION = 'conversation';

    /**
     * Kudy odpověď přišla ({@see self::VIA_CARD}, {@see self::VIA_CONVERSATION}): odpověď z rozhovoru nese jeho zprávy
     * ({@see self::messageOf()}), odpověď z karty ne. Porovnává se uložené pole, ne čeština.
     * TODO(#1613): část C přidá odpověď dohody.
     *
     * @param  array<string, mixed>  $answer
     */
    public static function viaOf(array $answer): string
    {
        return self::messageOf($answer) === null ? self::VIA_CARD : self::VIA_CONVERSATION;
    }

    /**
     * Vlastní slova, která do karty sám napsal (pole `text` bez jeho zpráv z rozhovoru), nebo `null`: vybraná možnost
     * ani odpověď zapsaná v rozhovoru jeho nová zpráva nejsou (#1828, ADR 0049 zásada 5).
     *
     * @param  array<string, mixed>  $answer
     */
    public static function typedOnCard(array $answer): ?string
    {
        $text = $answer['text'] ?? null;

        return is_string($text) && self::viaOf($answer) === self::VIA_CARD ? $text : null;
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
