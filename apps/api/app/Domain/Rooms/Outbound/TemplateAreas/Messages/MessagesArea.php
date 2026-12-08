<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\Messages;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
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

    public function about(): string
    {
        return 'o ostatním';
    }

    /**
     * Žádná akce do oblasti zpráv nepatří (#1613): zprávy zákazníkovi jsou šablony, akce odchozích zpráv (zařazení,
     * odeslání, stažení) jsou výslovně bez oblasti. Povolení zpráv proto nepustí žádnou akci.
     */
    public function markers(): array
    {
        return [];
    }
}
