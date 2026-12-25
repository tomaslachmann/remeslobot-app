<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\MessageReceipts;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Rooms\Outbound\TemplateAreas\DescribesAutonomy;
use App\Domain\Rooms\Outbound\TemplateAreas\DescribesTopic;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\MessagesArea;
use App\Domain\Rooms\Outbound\TemplateAreas\NarrowsArea;

/**
 * Úzká oblast: potvrzení, že Bára zprávu od zákazníka předala (šablona `receipt_confirmation` z myšlení, #56). Zakladatel
 * 25. 12. 2026: „vsechny akce jsou rizene dohodou“; vlastní oblast s výchozí „jednej sama a dej vědět“: „Ano, takto
 * (Doporučeno)“. Bez dohody vznikne karta jako v každé oblasti.
 *
 * Je uvnitř zpráv ({@see NarrowsArea}): co řemeslník řekne o zprávách, platí i pro potvrzení přijetí, dokud pro ně neřekne
 * něco užšího (zakladatel 25. 12. 2026: „Ano (Doporučeno)“).
 */
final readonly class MessageReceiptsArea implements ConfirmUntilGranted, DescribesAutonomy, DescribesTopic, NarrowsArea
{
    public const string NAME = 'message_receipts';

    public function name(): string
    {
        return self::NAME;
    }

    /** Pro větu zákazu („Sama nezahajuj zprávy o potvrzení přijetí.“). TODO(#746): text bez evalu. */
    public function about(): string
    {
        return 'o potvrzení přijetí';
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
}
