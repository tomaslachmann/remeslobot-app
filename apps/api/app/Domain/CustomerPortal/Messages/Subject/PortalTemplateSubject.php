<?php

namespace App\Domain\CustomerPortal\Messages\Subject;

use App\Domain\Quotes\Messages\QuoteMessageClaim;
use App\Domain\Rooms\Outbound\TemplateSubjects\TemplateSubject;
use App\Domain\Rooms\RoomMessage;

/**
 * Věcný předmět e-mailu se zprávou s odkazem do portálu (#2007; zakladatel 14. 12. 2026: „predmet ma byt predmet
 * emailu“): co zpráva nese ({@see self::what()}: druh dokladu a jeho číslo, nabídka, protokol) a název zakázky,
 * `„Nabídka – Koupelna Nováková“`. Název zakázky se řídí týmž pravidlem jako tělo zprávy (#2004; rozhodnutí
 * orchestrátora 15. 12. 2026, „jedna definice použitá všude“): jen název schválený řemeslníkem, který nese uložená
 * zpráva ({@see QuoteMessageClaim::approvedJobTitle()}); zpráva bez schváleného názvu má předmět jen „co nese“.
 * Společný základ modulů {@see TemplateSubject} šablon s odkazem `portal`; čte ve firmě z kontextu volajícího.
 */
abstract readonly class PortalTemplateSubject implements TemplateSubject
{
    /** Mezi tím, co zpráva nese, a názvem zakázky. */
    public const string SEPARATOR = ' – ';

    public function of(RoomMessage $message): string
    {
        $title = QuoteMessageClaim::approvedJobTitle($message);

        return $title === null ? $this->what($message) : $this->what($message).self::SEPARATOR.$title;
    }

    /** Co zpráva `$message` nese, bez zakázky (`„Faktura 2026000015“`, `„Nabídka“`). */
    abstract protected function what(RoomMessage $message): string;
}
