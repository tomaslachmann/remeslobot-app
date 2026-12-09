<?php

namespace App\Domain\Proposals\Types;

/**
 * Odpověď řemeslníka v uloženém tvaru. Závazná odpověď (souhlas s penězi nebo s něčím
 * pro zákazníka) potřebuje podpis zařízení, když ho návrh vyžaduje.
 */
final readonly class Answer
{
    /**
     * Pole vedle uložené odpovědi: kartu podle dohody o samostatnosti vyřídila Bára sama, řemeslník neodpověděl
     * (#1613 část C). Zapisuje ho `Decisions::answerByAgreement`; čte {@see self::byAgreement()}.
     * TODO(#1819): mobil u karty vyřízené dohodou ukazuje „Tvoje odpověď: …“ (apps/mobile/src/conversation/proposals/proposalTexts.ts); popisek podle by_agreement, znění schvaluje zakladatel.
     */
    public const string BY_AGREEMENT = 'by_agreement';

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
     * Vlastní slova, která do karty sám napsal (pole `text` bez jeho zpráv z rozhovoru), nebo `null`: vybraná možnost
     * ani odpověď zapsaná v rozhovoru jeho nová zpráva nejsou (#1828, ADR 0049 zásada 5).
     *
     * @param  array<string, mixed>  $answer
     */
    public static function typedOnCard(array $answer): ?string
    {
        $text = $answer['text'] ?? null;

        return is_string($text) && self::messageOf($answer) === null ? $text : null;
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

    /**
     * Odpověděla podle dohody Bára sama ({@see self::BY_AGREEMENT})? Pak to není jeho odpověď ani výrok, i když
     * `answered_by` je on: dohoda jedná za něj.
     *
     * @param  array<string, mixed>  $answer
     */
    public static function byAgreement(array $answer): bool
    {
        return ($answer[self::BY_AGREEMENT] ?? null) === true;
    }
}
