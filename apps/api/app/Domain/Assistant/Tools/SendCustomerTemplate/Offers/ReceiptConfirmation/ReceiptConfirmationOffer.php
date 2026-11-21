<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ReceiptConfirmation;

use App\Domain\Assistant\Replies\ReceiptConfirmationTemplate;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;
use App\Domain\Rooms\Outbound\Responses\RoomResponses;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomTimeline;

/**
 * Zpráva o přijetí z myšlení, že se řemeslník ozve ({@see ReceiptConfirmationTemplate}, neutrální šablona, #227).
 * Tvrzení nemá; že je pravdivá, ověří modul ze zpráv místnosti: zákazník napsal a na jeho poslední zprávu ještě nic
 * nedostal ({@see RoomResponses::respondedTo()}), ani tohle potvrzení. Bez zprávy zákazníka by „Děkuji za zprávu“
 * nesedělo a podruhé na tutéž zprávu taky ne.
 */
final readonly class ReceiptConfirmationOffer implements TemplateOffer
{
    public const string NOTHING_TO_CONFIRM = 'Zákazník nečeká na reakci na svou zprávu, potvrzení přijetí neodešlo.';

    public function name(): string
    {
        return ReceiptConfirmationTemplate::NAME;
    }

    public function description(): string
    {
        return 'zákazník napsal a nikdo mu zatím neodpověděl: poděkování, že zprávu předáš řemeslníkovi a ten se ozve (bez tvrzení)';
    }

    public function claimKinds(): array
    {
        return [];
    }

    public function claims(array $ids, array $focus): array|string
    {
        $room = $focus['room_id'];
        $input = $room === null ? null : app(RoomTimeline::class)->replyInput($room, null);

        if ($room === null || $input === null || app(RoomResponses::class)->respondedTo($room, $input->id)) {
            return self::NOTHING_TO_CONFIRM;
        }

        return RoomMessage::keptTemplate(ReceiptConfirmationTemplate::NAME)->where('reply_to_id', $input->id)->exists() ? self::NOTHING_TO_CONFIRM : [];
    }
}
