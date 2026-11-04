<?php

namespace App\Domain\Rooms\Channels\Sms;

use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\Rooms\Channels\DispatchResult;
use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\Channels\Recipient;
use App\Domain\Rooms\Channels\Transport;
use App\Domain\Sms\SmsSender;
use App\Support\Tenancy\CompanyContext;

/**
 * Odeslání SMS přes port SMS z #13 ({@see SmsSender}, dnes jen fake ovladač, nic neodejde
 * ven). Číslo je kontakt druhu, kterým SMS kanál pozná odesílatele, u člověka, kterému zpráva
 * patří (autor zprávy, na kterou odpovídá; jinak člověk místnosti). Bez člověka nebo čísla
 * nemá kam poslat (`failed`, `no_address`). Má-li člověk čísel víc, bere nejstarší: příchozí
 * zpráva číslo odesílatele neukládá (otevřená otázka v PR #186).
 *
 * Moje rozhodnutí (implementace, #36): port SMS zatím nevrací ID u poskytovatele a neumí
 * dohledání, takže dohledání vrátí „pořád se neví“ a o opakování rozhodne řemeslník. Operátora
 * s doručenkami a dohledáním přinese #37 (#17) v ovladači SMS, tento modul se nezmění.
 */
final readonly class SmsTransport implements Transport
{
    public function __construct(private SmsSender $sender, private SmsChannel $channel) {}

    public function name(): string
    {
        return 'sms';
    }

    public function send(OutgoingMessage $message): DispatchResult
    {
        $phone = $this->phone($message->companyId, $message->personId);

        if ($phone === null) {
            return DispatchResult::failed('no_address');
        }
        $this->sender->send($phone, $message->body);

        return DispatchResult::sent();
    }

    public function lookup(OutgoingMessage $message): DispatchResult
    {
        return DispatchResult::unknown();
    }

    /** Člověk, kterému zpráva patří, má číslo. */
    public function reaches(Recipient $recipient): bool
    {
        return $this->phone($recipient->companyId, $recipient->personId) !== null;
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
