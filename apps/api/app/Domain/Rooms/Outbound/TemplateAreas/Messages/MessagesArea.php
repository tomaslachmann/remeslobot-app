<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\Messages;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Rooms\Outbound\TemplateAreas\DescribesAutonomy;
use App\Domain\Rooms\Outbound\TemplateAreas\DescribesBan;
use App\Domain\Rooms\Outbound\TemplateAreas\DescribesInitiatedNotify;
use App\Domain\Rooms\Outbound\TemplateAreas\DescribesNotify;
use App\Domain\Rooms\Outbound\TemplateAreas\DescribesTopic;
use App\Domain\Rooms\Outbound\TemplateAreas\HoldsOwnTexts;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rules\Kinds\AreaWords;
use App\Domain\Rules\Kinds\Spoken;

/**
 * Oblast zpráv: slibující šablona, která nepatří k termínům ani penězům, třeba upomínka (zakladatel 5. 11. 2026:
 * „Zprávy (Recommended)“). Na potvrzení, dokud řemeslník oblast nepovolí. Šablona sem patří, jen když to řekne
 * výslovně ({@see MessageTemplate::area()}, #1613).
 */
final readonly class MessagesArea implements ConfirmUntilGranted, DescribesAutonomy, DescribesBan, DescribesInitiatedNotify, DescribesNotify, DescribesTopic, HoldsOwnTexts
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

    /** Znění schválil zakladatel 29. 12. 2026 („Běžné zprávy (Recommended)“). */
    public function banSentence(): string
    {
        return 'Běžné zprávy zákazníkům sama nepiš.';
    }

    public function liftedBanSentence(): string
    {
        return 'Běžné zprávy zákazníkům psát můžeš.';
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

    /** Znění schválil zakladatel 28. 12. 2026 („Schvaluji (Recommended)“, review #2562 B1). TODO(#746): text pro model bez evalu. */
    public function notifyAbout(): string
    {
        return 'o ostatních zprávách zákazníkům';
    }

    /** Znění schválil zakladatel 28. 12. 2026 („Schvaluji (Recommended)“, review #2562 B1). */
    public function notifyInitiatedAbout(): string
    {
        return 'o ostatních zprávách, které zákazníkům píšeš';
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

    public function words(): AreaWords
    {
        return new AreaWords(
            'u běžných zpráv',
            'u běžných zpráv',
            'běžné zprávy',
            new Spoken('běžné zprávy zákazníkům psal{a} {sama}', 'běžné zprávy zákazníkům píšu {sama}'),
            new Spoken('běžné zprávy zákazníkům {sama} nepsal{a}', 'běžné zprávy zákazníkům {sama} nepíšu'),
            new Spoken('běžné zprávy zákazníkům mohl{a} psát', 'běžné zprávy zákazníkům psát můžu'),
        );
    }
}
