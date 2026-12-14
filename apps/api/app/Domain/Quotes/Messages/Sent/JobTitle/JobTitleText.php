<?php

namespace App\Domain\Quotes\Messages\Sent\JobTitle;

use Normalizer;

/**
 * Jediné zkrácení názvu zakázky pro zprávu o nabídce (#2004), společné pro schválený název ({@see ApprovedJobTitle})
 * i název v náhledu karty ({@see ProposedJobTitle}), takže karta ukáže přesně to, co po souhlasu odejde. Text je v NFC
 * (složená diakritika se na hraně řezu nerozpadne), bílé znaky jsou jedna mezera, ať zalomení řádku v názvu nerozbije
 * větu, a délka nejvýš {@see self::MAX_LENGTH} znaků i s výpustkou, ať SMS neroste s délkou názvu (40 vybrala
 * implementace, ticket říká „pevný počet znaků“).
 */
final class JobTitleText
{
    /** Klíč názvu zakázky v náhledu karty „Poslat nabídku?“. */
    public const string PREVIEW_KEY = 'job_title';

    /** Nejdelší název ve zprávě ve znacích, i s výpustkou. */
    public const int MAX_LENGTH = 40;

    /** Název `$title` upravený pro zprávu; `null`, když po úpravě nic nezbude. */
    public static function shortened(string $title): ?string
    {
        $normalized = Normalizer::normalize($title, Normalizer::FORM_C);
        $title = trim((string) preg_replace('/\s+/u', ' ', is_string($normalized) ? $normalized : $title));
        if ($title === '') {
            return null;
        }

        return mb_strlen($title) > self::MAX_LENGTH ? rtrim(mb_substr($title, 0, self::MAX_LENGTH - 1)).'…' : $title;
    }
}
