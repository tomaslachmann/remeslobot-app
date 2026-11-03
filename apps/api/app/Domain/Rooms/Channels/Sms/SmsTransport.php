<?php

namespace App\Domain\Rooms\Channels\Sms;

use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\Rooms\Channels\DispatchResult;
use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\Channels\Transport;
use App\Domain\Sms\SmsSender;
use App\Support\Tenancy\CompanyContext;

/**
 * Odeslání SMS přes port SMS z #13 ({@see SmsSender}, dnes jen fake ovladač, nic neodejde
 * ven). Číslo je telefon člověka místnosti; místnost bez člověka nebo člověk bez čísla nemá
 * kam poslat (`failed`, `no_address`).
 *
 * Moje rozhodnutí (implementace, #36): port SMS zatím nevrací ID u poskytovatele a neumí
 * dohledání, takže dohledání vrátí „pořád se neví“ a o opakování rozhodne řemeslník. Operátora
 * s doručenkami a dohledáním přinese #37 (#17) v ovladači SMS, tento modul se nezmění.
 */
final readonly class SmsTransport implements Transport
{
    public function __construct(private SmsSender $sender) {}

    public function name(): string
    {
        return 'sms';
    }

    public function send(OutgoingMessage $message): DispatchResult
    {
        $phone = $this->phone($message);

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

    private function phone(OutgoingMessage $message): ?string
    {
        if ($message->personId === null) {
            return null;
        }
        $phone = CompanyContext::run($message->companyId, fn () => PersonIdentifier::query()
            ->where('person_id', $message->personId)
            ->where('type', 'phone')
            ->orderBy('created_at')
            ->value('value_normalized'));

        return is_string($phone) ? $phone : null;
    }
}
