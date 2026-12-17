<?php

namespace App\Domain\Quotes\Messages\FollowUp;

use App\Domain\CustomerPortal\Messages\Subject\PortalTemplateSubject;
use App\Domain\Rooms\RoomMessage;

/**
 * Předmět e-mailu s připomenutím nabídky (#56, #2007): `„Připomenutí nabídky – Koupelna Nováková“`. Název zakázky přidá
 * {@see PortalTemplateSubject}, jen když ho připomenutí převzalo schválený ze zprávy o nabídce; jinak jen
 * `„Připomenutí nabídky“`.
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
