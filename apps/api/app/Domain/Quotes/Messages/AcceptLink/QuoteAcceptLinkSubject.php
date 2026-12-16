<?php

namespace App\Domain\Quotes\Messages\AcceptLink;

use App\Domain\CustomerPortal\Messages\Subject\PortalTemplateSubject;
use App\Domain\Rooms\RoomMessage;

/**
 * Předmět e-mailu s odkazem na přijetí nabídky (#2007): `„Přijetí nabídky“`. Odkaz posílá Bára bez schválení názvu
 * řemeslníkem, takže název zakázky nenese ({@see PortalTemplateSubject}).
 */
final readonly class QuoteAcceptLinkSubject extends PortalTemplateSubject
{
    public function name(): string
    {
        return QuoteAcceptLinkTemplate::NAME;
    }

    protected function what(RoomMessage $message): string
    {
        return 'Přijetí nabídky';
    }
}
