<?php

namespace App\Domain\Rooms\Outbound\Templates\Areas\Messages;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Rooms\Outbound\Templates\Areas\TemplateArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;

/**
 * Oblast zpráv: slibující šablona, která nepatří k termínům ani penězům, třeba upomínka (zakladatel 5. 11. 2026:
 * „Zprávy (Recommended)“). Na potvrzení, dokud řemeslník oblast nepovolí. Šablona, která zařazení neřekne, patří
 * sem (fail-closed, {@see MessageTemplate::area()}).
 */
final readonly class MessagesArea implements ConfirmUntilGranted, TemplateArea
{
    public const string NAME = 'messages';

    public function name(): string
    {
        return self::NAME;
    }
}
