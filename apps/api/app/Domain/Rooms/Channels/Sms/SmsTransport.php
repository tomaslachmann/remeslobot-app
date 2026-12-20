<?php

namespace App\Domain\Rooms\Channels\Sms;

use App\Domain\Company\Numbers\AssistantNumbers;
use App\Domain\Rooms\Channels\DispatchResult;
use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\Channels\Recipient;
use App\Domain\Rooms\Channels\Transport;
use App\Domain\Sms\SmsMessage;
use App\Domain\Sms\SmsSender;
use App\Domain\Sms\Usage\SmsUsages;

/**
 * Odeslání SMS přes port SMS ({@see SmsSender}, ovladač podle `sms.driver`). Zpráva jde z čísla parťáka
 * firmy ({@see AssistantNumbers}); firma bez čísla SMS nenabízí a neposílá (`failed`, `no_sender_number`).
 * Číslo příjemce vybere {@see SmsNumbers} u člověka, kterému zpráva patří (autor zprávy, na kterou odpovídá; jinak
 * člověk místnosti): číslo, ze kterého ta zpráva přišla, jinak číslo člověka, na které jde SMS (#1037). Bez člověka
 * nemá kam poslat (`failed`, `no_address`), bez čísla, na které jde SMS, taky ne (`failed`, `no_sms_number`).
 * Na číslo parťáka samotného SMS neodejde: ochrana proti smyčce (`failed`, `own_number`).
 *
 * Výsledek ovladače se převezme beze změny: přijato s ID u poskytovatele, odmítnuto s kódem, nebo se neví.
 * Dohledání vrací „pořád se neví“: Vonage stav podle ID zprávy dohledá jen placeným Reports API (účtuje
 * se za záznam), které se bez souhlasu zakladatele nespouští (#1034). Rozhodne opožděná doručenka
 * (`DeliveryReceipts`), nebo po třech dohledáních řemeslník (#36).
 */
final readonly class SmsTransport implements Transport
{
    public function __construct(private SmsSender $sender, private SmsNumbers $phones, private AssistantNumbers $numbers, private SmsUsages $usages) {}

    public function name(): string
    {
        return 'sms';
    }

    public function send(OutgoingMessage $message): DispatchResult
    {
        $from = $this->numbers->numberOf($message->companyId);
        if ($from === null) {
            return DispatchResult::failed('no_sender_number');
        }
        if ($message->personId === null) {
            return DispatchResult::failed('no_address');
        }
        $to = $this->phones->of($message->companyId, $message->personId, $message->senderIdentifierId);
        if ($to === null) {
            return DispatchResult::failed('no_sms_number');
        }
        if ($to === $from) {
            return DispatchResult::failed('own_number');
        }
        $result = $this->sender->send(new SmsMessage($from, $to, $message->body, $message->reference));
        if ($result->reason === null) {
            // Přijatá i neznámá (mohla odejít): počet částí z textu, cenu a skutečný počet doplní doručenka (#1035).
            $this->usages->recordSent($message->companyId, $message->reference, $message->body);
        }
        if ($result->provider !== null && $result->providerMessageId !== null) {
            return DispatchResult::sent($result->provider, $result->providerMessageId);
        }

        return $result->reason === null ? DispatchResult::unknown() : DispatchResult::failed($result->reason);
    }

    public function lookup(OutgoingMessage $message): DispatchResult
    {
        return DispatchResult::unknown();
    }

    public function address(Recipient $recipient): ?string
    {
        return $recipient->personId === null ? null : $this->phones->of($recipient->companyId, $recipient->personId, $recipient->senderIdentifierId);
    }

    /**
     * Ovladač doručuje ({@see SmsSender::delivers()}: Vonage s klíčem, falešný jen lokálně a v testech), firma má
     * číslo parťáka a člověk, kterému zpráva patří, má jiné číslo, na které jde SMS ({@see SmsNumbers}).
     */
    public function reaches(Recipient $recipient): bool
    {
        if (! $this->sender->delivers() || $recipient->personId === null) {
            return false;
        }
        $from = $this->numbers->numberOf($recipient->companyId);
        $to = $this->phones->of($recipient->companyId, $recipient->personId, $recipient->senderIdentifierId);

        return $from !== null && $to !== null && $to !== $from;
    }
}
