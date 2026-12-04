<?php

namespace App\Domain\Rooms\Channels\Sms;

use App\Domain\Company\Numbers\AssistantNumbers;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\Rooms\Channels\DispatchResult;
use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\Channels\Recipient;
use App\Domain\Rooms\Channels\Transport;
use App\Domain\Sms\SmsMessage;
use App\Domain\Sms\SmsSender;
use App\Domain\Sms\Usage\SmsUsages;
use App\Support\Tenancy\CompanyContext;

/**
 * Odeslání SMS přes port SMS ({@see SmsSender}, ovladač podle `sms.driver`). Zpráva jde z čísla parťáka
 * firmy ({@see AssistantNumbers}); firma bez čísla SMS nenabízí a neposílá (`failed`, `no_sender_number`).
 * Číslo příjemce je kontakt druhu, kterým SMS kanál pozná odesílatele, u člověka, kterému zpráva patří
 * (autor zprávy, na kterou odpovídá; jinak člověk místnosti). Bez člověka nebo čísla nemá kam poslat
 * (`failed`, `no_address`). Má-li člověk čísel víc, bere nejstarší (TODO(#1037): adresa odpovědi).
 * Na číslo parťáka samotného SMS neodejde: ochrana proti smyčce (`failed`, `own_number`).
 *
 * Výsledek ovladače se převezme beze změny: přijato s ID u poskytovatele, odmítnuto s kódem, nebo se neví.
 * Dohledání vrací „pořád se neví“: Vonage stav podle ID zprávy dohledá jen placeným Reports API (účtuje
 * se za záznam), které se bez souhlasu zakladatele nespouští (#1034). Rozhodne opožděná doručenka
 * (`DeliveryReceipts`), nebo po třech dohledáních řemeslník (#36).
 */
final readonly class SmsTransport implements Transport
{
    public function __construct(private SmsSender $sender, private SmsChannel $channel, private AssistantNumbers $numbers, private SmsUsages $usages) {}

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
        $to = $this->phone($message->companyId, $message->personId);
        if ($to === null) {
            return DispatchResult::failed('no_address');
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

    /**
     * Ovladač doručuje ({@see SmsSender::delivers()}: Vonage s klíčem, falešný jen lokálně a v testech), firma má
     * číslo parťáka a člověk, kterému zpráva patří, má jiné číslo.
     */
    public function reaches(Recipient $recipient): bool
    {
        if (! $this->sender->delivers()) {
            return false;
        }
        $from = $this->numbers->numberOf($recipient->companyId);
        $to = $this->phone($recipient->companyId, $recipient->personId);

        return $from !== null && $to !== null && $to !== $from;
    }

    private function phone(string $companyId, ?string $personId): ?string
    {
        if ($personId === null) {
            return null;
        }
        $phone = CompanyContext::run($companyId, fn () => PersonIdentifier::query()
            ->where('person_id', $personId)
            ->where('type', $this->channel->senderIdentifierType())
            ->orderBy('created_at')
            ->value('value_normalized'));

        return is_string($phone) ? $phone : null;
    }
}
