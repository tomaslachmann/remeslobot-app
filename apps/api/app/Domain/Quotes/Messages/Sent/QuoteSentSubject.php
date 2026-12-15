<?php

namespace App\Domain\Quotes\Messages\Sent;

use App\Domain\CustomerPortal\Messages\Subject\PortalTemplateSubject;
use App\Domain\Rooms\RoomMessage;

/**
 * Předmět e-mailu se zprávou o odeslané nabídce (#2007): `„Nabídka – Koupelna Nováková“`. Nabídka číslo nemá, je vždy
 * u zakázky; zakázku přidá {@see PortalTemplateSubject} z odkazu zprávy.
 */
final readonly class QuoteSentSubject extends PortalTemplateSubject
{
    public function name(): string
    {
        return QuoteSentTemplate::NAME;
    }

    protected function what(RoomMessage $message): string
    {
        return 'Nabídka';
    }
}
