<?php

namespace App\Domain\Quotes\Messages\Sent;

use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Quotes\Messages\QuoteMessageClaim;

/**
 * Název zakázky ve zprávě o nabídce jako text schválený řemeslníkem (#2004, dodatek ADR 0041), vzor jako schválená
 * odpověď (`ApprovedReply`): karta „Poslat nabídku?“ nese název v náhledu (`preview.job_title`), takže ho kryje otisk
 * příkazu a podpis, a do zprávy, která odejde, se dostane jen ze schváleného příkazu ({@see self::approved()}).
 * Je to jediný typ s textem, který smí nést tvrzení šablony ({@see QuoteMessageClaim}); `OutboundBoundaryTest` ho
 * pouští jménem a Arch hlídá, že ho používá jen zpráva o nabídce. Bez schválení řemeslníkem (karta bez názvu, odeslání
 * bez karty) název ve zprávě není.
 *
 * Text je zkrácený na {@see self::MAX_LENGTH} znaků i s výpustkou a bílé znaky jsou jedna mezera, ať SMS neroste
 * s délkou názvu a zalomení řádku v názvu nerozbije větu.
 */
final readonly class ApprovedJobTitle
{
    /** Klíč názvu zakázky v náhledu karty. */
    public const string PREVIEW_KEY = 'job_title';

    /** Nejdelší název ve zprávě ve znacích, i s výpustkou. */
    public const int MAX_LENGTH = 40;

    private function __construct(public string $text) {}

    /** Název z náhledu schválené karty `$command`; `null`, když ho karta nenese nebo je prázdný. */
    public static function approved(ApprovedCommand $command): ?self
    {
        $title = data_get($command->input, 'preview.'.self::PREVIEW_KEY);

        return is_string($title) ? self::shortened($title) : null;
    }

    /**
     * Název `$title` pro znění zprávy na kartě, kterou řemeslník teprve schvaluje (`preview.message`): text jen ukáže,
     * nic neodesílá. Odeslání bere název jen ze schváleného příkazu ({@see self::approved()}).
     */
    public static function shownOnCard(string $title): ?self
    {
        return self::shortened($title);
    }

    private static function shortened(string $title): ?self
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));
        if ($title === '') {
            return null;
        }

        return new self(mb_strlen($title) > self::MAX_LENGTH ? rtrim(mb_substr($title, 0, self::MAX_LENGTH - 1)).'…' : $title);
    }
}
