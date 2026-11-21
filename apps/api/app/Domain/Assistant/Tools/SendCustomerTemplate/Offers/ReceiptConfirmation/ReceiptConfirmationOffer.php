<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ReceiptConfirmation;

use App\Domain\Assistant\Replies\Owed\OwedTemplates;
use App\Domain\Assistant\Replies\ReceiptConfirmationTemplate;
use App\Domain\Assistant\Replies\Waiting\WaitingForTradesman;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\RoomTimeline;

/**
 * Zpráva o přijetí z myšlení, že se řemeslník ozve ({@see ReceiptConfirmationTemplate}, neutrální šablona, #227).
 * Tvrzení nemá; že je pravdivá, ověří modul ze stavu místnosti, ne z textu:
 *
 * - „předám ji řemeslníkovi“ platí, jen když o věci řemeslník ví: v místnosti nebo nad subjektem tahu (zakázka
 *   zákazníka, review #1261 L2) čeká karta nebo otázka, na kterou se ještě neozval
 *   ({@see WaitingForTradesman::cardWaits()}), i z tohoto tahu (review #1261 S3);
 * - zákazník šablonu potřebuje ({@see OwedTemplates::owedInitiated()}, stejné pravidlo jako v rozhovoru se zákazníkem,
 *   jen bez výjimky nepotvrzeného termínu, review #1261 S1): napsal, na poslední zprávu nic nemá, potvrzení k ní ještě
 *   nedostal (ani vrácené či stažené) a slib, že se řemeslník ozve, už nemá z dřívějška (review #1261 S2).
 *
 * TODO(#227): slib kvůli kartě nad zakázkou „Ticho je OK“ ({@see WaitingForTradesman::withholds()}) zatím nevidí,
 * takže zákazník, který napíše znovu, může dostat druhý slib (review #1261 kolo 3, L2); řeší část 2c.
 */
final readonly class ReceiptConfirmationOffer implements TemplateOffer
{
    public const string NOTHING_TO_CONFIRM = 'Zákazník nečeká na reakci na svou zprávu, potvrzení přijetí neodešlo.';

    public const string TRADESMAN_UNAWARE = 'Řemeslník o zprávě zákazníka zatím neví (nečeká u něj karta ani otázka), potvrzení „předám ji“ by nesedělo a neodešlo. Nejdřív se ho zeptej.';

    public function __construct(private OwedTemplates $owed, private WaitingForTradesman $waiting) {}

    public function name(): string
    {
        return ReceiptConfirmationTemplate::NAME;
    }

    public function description(): string
    {
        return 'zákazník napsal, nikdo mu zatím neodpověděl a řemeslníka ses na to už zeptala: poděkování, že zprávu předáš a řemeslník se ozve (bez tvrzení)';
    }

    public function claimKinds(): array
    {
        return [];
    }

    public function claims(array $ids, array $focus): array|string
    {
        $room = $focus['room_id'];
        $input = $room === null ? null : app(RoomTimeline::class)->replyInput($room, null);
        if ($room === null || $input === null) {
            return self::NOTHING_TO_CONFIRM;
        }
        if (! $this->waiting->cardWaits($room, null, $focus['proposal_subject'])) {
            return self::TRADESMAN_UNAWARE;
        }

        return $this->owed->owedInitiated($room, ReceiptConfirmationTemplate::NAME, InitiatedBy::Assistant, $input->id) ? [] : self::NOTHING_TO_CONFIRM;
    }

    public function messageKey(array $ids, string $key): string
    {
        return $key;
    }
}
