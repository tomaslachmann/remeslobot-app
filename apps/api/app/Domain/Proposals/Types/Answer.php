<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Allowances\CardAllowances;
use App\Domain\Proposals\CardConversation;

/**
 * Odpověď řemeslníka v uloženém tvaru. Závazná odpověď (souhlas s penězi nebo s něčím
 * pro zákazníka) potřebuje podpis zařízení, když ho návrh vyžaduje.
 */
final readonly class Answer
{
    /**
     * Pole vedle uložené odpovědi: kartu podle dohody o samostatnosti vyřídila Bára sama, řemeslník neodpověděl
     * (#1613 část C). Zapisuje ho `Decisions::answerByAgreement`; čte {@see self::byAgreement()}. Popisek ukazuje
     * mobil (`proposalTexts.byAgreement`).
     */
    public const string BY_AGREEMENT = 'by_agreement';

    /** Pole vedle odpovědi: jeho zprávy z tahu v rozhovoru (#830). Zapisuje `Decisions`; čte {@see self::messageOf()}. */
    public const string MESSAGE = 'message';

    /** Pole vedle odpovědi: jeho slova, podle kterých Bára vybrala možnost (#1604). Zapisuje `Decisions::answerForUser`. */
    public const string SAID = 'said';

    /**
     * Pole vedle odpovědi: ID záznamu rozhovoru, ve kterém ta slova řekl (#1819). Zapisuje `Decisions`; podle něj kontrola
     * zprávy zákazníkovi ví, na kterou kartu která jeho věta odpovídala.
     */
    public const string ENTRY = 'entry_id';

    /**
     * Volba „příště se neptat“ ({@see CardAllowances}, #488): v odpovědi z karty co řemeslník povoluje (`area`, `for`),
     * v uložené totéž, když se povolení zapsalo. Přes druh návrhu nejde; čte ji `Decisions` a stopa kroku.
     */
    public const string ALLOW = 'allow';

    /**
     * @param  array<string, mixed>  $value
     */
    public function __construct(
        public array $value,
        public bool $binding = false,
        /** Proč takhle nesmí odpovědět člen, i když dohoda ano: neřekl, kdy zprávu poslat (#2550). */
        public ?Rejection $incomplete = null,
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
     * Jeho vlastní slova u odpovědi `$answer`: co napsal do karty, nebo věta z rozhovoru, podle které Bára volbu
     * vybrala ({@see self::SAID}). Ťuknutí na volbu slova nemá.
     *
     * @param  array<string, mixed>  $answer
     */
    public static function ownWords(array $answer): ?string
    {
        $words = $answer['text'] ?? $answer[self::SAID] ?? null;

        return is_string($words) ? $words : null;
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
        $message = $answer[self::MESSAGE] ?? null;

        return is_string($message) ? $message : null;
    }

    /**
     * Záznam rozhovoru, ve kterém řemeslník řekl větu, podle které Bára kartu vyřídila ({@see self::ENTRY}); ťuknutí ani
     * odpověď dohody ho nemají.
     *
     * @param  array<string, mixed>  $answer
     */
    public static function entryOf(array $answer): ?string
    {
        $entryId = $answer[self::ENTRY] ?? null;

        return is_string($entryId) ? $entryId : null;
    }

    /**
     * Odpověď bez značek systému vedle ní ({@see self::BY_AGREEMENT}, {@see self::MESSAGE}, {@see self::SAID},
     * {@see self::ENTRY}, {@see self::ALLOW}, {@see CardConversation::AWAITED}): to, co řemeslník opravdu odpověděl, v tvaru, v jakém ji karta nabízí.
     *
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     */
    public static function given(array $answer): array
    {
        return array_diff_key($answer, [self::BY_AGREEMENT => true, self::MESSAGE => true, self::SAID => true, self::ENTRY => true, self::ALLOW => true, CardConversation::AWAITED => true]);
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
