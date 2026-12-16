<?php

namespace App\Domain\Quotes\Messages\FollowUp;

use App\Domain\CustomerPortal\Messages\Subject\PortalTemplateSubject;
use App\Domain\Rooms\RoomMessage;

/**
 * Předmět e-mailu s připomenutím nabídky (#56, #2007): `„Připomenutí nabídky“`. Připomenutí posílá Bára bez schválení
 * názvu řemeslníkem, takže název zakázky nenese ({@see PortalTemplateSubject}).
 */
final readonly class QuoteFollowUpSubject extends PortalTemplateSubject
{
    public function name(): string
    {
        return QuoteFollowUpTemplate::NAME;
    }

    protected function what(RoomMessage $message): string
    {
        return 'Připomenutí nabídky';
    }
}
