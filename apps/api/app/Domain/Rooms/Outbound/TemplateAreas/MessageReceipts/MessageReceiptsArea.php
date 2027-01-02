<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\MessageReceipts;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Rooms\Outbound\TemplateAreas\DescribesAutonomy;
use App\Domain\Rooms\Outbound\TemplateAreas\DescribesBan;
use App\Domain\Rooms\Outbound\TemplateAreas\DescribesTopic;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\MessagesArea;
use App\Domain\Rooms\Outbound\TemplateAreas\NarrowsArea;
use App\Domain\Rules\Kinds\AreaWords;
use App\Domain\Rules\Kinds\Spoken;

/**
 * Úzká oblast: potvrzení, že Bára zprávu od zákazníka předala (šablona `receipt_confirmation` z myšlení, #56). Zakladatel
 * 25. 12. 2026: „vsechny akce jsou rizene dohodou“; vlastní oblast s výchozí „jednej sama“: „Ano, takto
 * (Doporučeno)“. Bez dohody vznikne karta jako v každé oblasti.
 *
 * Je uvnitř zpráv ({@see NarrowsArea}): co řemeslník řekne o zprávách, platí i pro potvrzení přijetí, dokud pro ně neřekne
 * něco užšího (zakladatel 25. 12. 2026: „Ano (Doporučeno)“).
 */
final readonly class MessageReceiptsArea implements ConfirmUntilGranted, DescribesAutonomy, DescribesBan, DescribesTopic, NarrowsArea
{
    public const string NAME = 'message_receipts';

    public function name(): string
    {
        return self::NAME;
    }

    /** TODO(#746): text bez evalu. */
    public function about(): string
    {
        return 'o potvrzení přijetí';
    }

    /** Znění schválil zakladatel 29. 12. 2026 („Přijetí nepotvrzuj (Recommended)“). */
    public function banSentence(): string
    {
        return 'Přijetí zpráv zákazníkům sama nepotvrzuj.';
    }

    public function liftedBanSentence(): string
    {
        return 'Přijetí zpráv zákazníkům potvrzovat můžeš.';
    }

    /** Znění zakladatele z 25. 12. 2026; čárka na konci zavírá vedlejší větu. TODO(#746): text bez evalu. */
    public function autonomyAbout(): string
    {
        return 'o potvrzení, že jsi zprávu od zákazníka předala,';
    }

    public function within(): string
    {
        return MessagesArea::NAME;
    }

    /** TODO(#746): text bez evalu. */
    public function topicAbout(): string
    {
        return 'potvrzení, že je zpráva zákazníka předaná řemeslníkovi';
    }

    /** Značkou je sama oblast: dohoda pouští přímo šablonu, která do ní patří (brána se na ni ptá třídou oblasti). */
    public function markers(): array
    {
        return [self::class];
    }

    public function words(): AreaWords
    {
        return new AreaWords(
            'u potvrzení přijetí zpráv',
            'u potvrzení přijetí zpráv',
            'potvrzení přijetí zpráv',
            new Spoken('zákazníkům {sama} potvrzoval{a}, že jejich zpráva dorazila', 'zákazníkům {sama} potvrzuju, že jejich zpráva dorazila'),
            new Spoken('zákazníkům {sama} nepotvrzoval{a}, že jejich zpráva dorazila', 'zákazníkům {sama} nepotvrzuju, že jejich zpráva dorazila'),
            new Spoken('zákazníkům mohl{a} potvrzovat, že jejich zpráva dorazila', 'zákazníkům můžu potvrzovat, že jejich zpráva dorazila'),
        );
    }
}
