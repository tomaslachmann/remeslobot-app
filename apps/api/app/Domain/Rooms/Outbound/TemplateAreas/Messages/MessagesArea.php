<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\Messages;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Rooms\Outbound\TemplateAreas\DescribesAutonomy;
use App\Domain\Rooms\Outbound\TemplateAreas\DescribesTopic;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;

/**
 * Oblast zpráv: slibující šablona, která nepatří k termínům ani penězům, třeba upomínka (zakladatel 5. 11. 2026:
 * „Zprávy (Recommended)“). Na potvrzení, dokud řemeslník oblast nepovolí. Šablona sem patří, jen když to řekne
 * výslovně ({@see MessageTemplate::area()}, #1613).
 */
final readonly class MessagesArea implements ConfirmUntilGranted, DescribesAutonomy, DescribesTopic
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
     * Dohoda o samostatnosti ve zprávách pustí jen zprávy vlastními slovy ({@see InMessagesArea}) a potvrzení přijetí (užší
     * oblast, #56; zakladatel 25. 12. 2026: „Ano (Doporučeno)“), ne upomínky a další šablony (zakladatel 14. 12. 2026:
     * „Jen vlastní zprávy Báry (Doporučeno)“). TODO(#746): text bez evalu.
     */
    public function autonomyAbout(): string
    {
        return 'o zprávách zákazníkům vlastními slovy a o potvrzení přijetí jejich zpráv';
    }

    /** TODO(#746): text bez evalu. */
    public function topicAbout(): string
    {
        return 'všeho ostatního (i zpráva s přiloženým dokumentem)';
    }

    /**
     * Do oblasti zpráv patří jen vlastní text, který Bára zákazníkovi zahajuje sama ({@see InMessagesArea}, #2023).
     * Šablony ani akce odchozích zpráv (zařazení, odeslání, stažení) značku nenesou: šablona zpráv jde dál kartou.
     */
    public function markers(): array
    {
        return [InMessagesArea::class];
    }
}
