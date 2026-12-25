<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Rechecks\LostSupport;

use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ExplainsLostSupport;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Rooms\Outbound\Rechecks\ExplainsStop;
use App\Domain\Rooms\Outbound\Rechecks\RechecksEveryOrigin;
use App\Domain\Rooms\RoomMessage;

/**
 * Zpráva s tvrzením (cena nabídky, zůstatek faktury) čeká na odeslání, po souhlasu „Ráno v …“, „Poslat znovu?“ i „Poslat i tak?“, a údaj
 * mezitím ztratil oporu: neodejde (zakladatel 25. 12. 2026: „Neposlat a říct Vám to (Doporučeno)“). Co je bez opory, říká
 * jen {@see ReplyClaims::lostSupport()}, stejně jako u nedoručené zprávy posílané znovu; zprávu drží jen druhy tvrzení
 * {@see ExplainsLostSupport}. Řemeslníkovi to řekne modul druhu
 * ({@see LostSupportNotice}).
 *
 * Rozhoduje dnešní stav, ne kdy se změnil: starou cenu nepustí ani pozdější souhlas s opakováním. Rozhodnutí
 * „Nepřeověřovat“ (18. 11. 2026) platí dál pro to, že zákazník mezitím napsal.
 */
final readonly class LostSupportRecheck implements ExplainsStop, RechecksEveryOrigin
{
    public const string NAME = 'claim_lost_support';

    public function name(): string
    {
        return self::NAME;
    }

    /** Údaj, který neplatí, neodejde ani se souhlasem řemeslníka. */
    public function askOnRetry(): bool
    {
        return false;
    }

    /** TODO(#746): text pro model bez evalu. */
    public function whyNotSent(): string
    {
        return 'Neodešla, protože údaj v ní mezitím přestal platit, třeba cena nabídky, kterou řemeslník změnil, nebo kolik zbývá zaplatit na faktuře.';
    }

    /** Tvrzení se berou z kontejneru až u zprávy, která nějaká nese: přeověření se skládají při každém převzetí zprávy. */
    public function stillValid(RoomMessage $message): bool
    {
        $claims = $message->claims ?? [];

        return $claims === [] || app(ReplyClaims::class)->lostSupport($message->company_id, $message->room_id, $message->channel, $claims) === null;
    }
}
