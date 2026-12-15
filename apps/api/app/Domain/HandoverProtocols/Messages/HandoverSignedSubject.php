<?php

namespace App\Domain\HandoverProtocols\Messages;

use App\Domain\CustomerPortal\Messages\Subject\PortalTemplateSubject;
use App\Domain\Rooms\RoomMessage;

/**
 * Předmět e-mailu s podepsaným předávacím protokolem (#2007): `„Předávací protokol“`. Zpráva nenese název zakázky
 * schválený řemeslníkem, takže ani předmět ({@see PortalTemplateSubject}).
 */
final readonly class HandoverSignedSubject extends PortalTemplateSubject
{
    public function name(): string
    {
        return HandoverSignedTemplate::NAME;
    }

    protected function what(RoomMessage $message): string
    {
        return 'Předávací protokol';
    }
}
