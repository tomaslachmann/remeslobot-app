<?php

namespace App\Domain\Assistant\Tools\PersonContact;

use App\Domain\Assistant\Subjects\HistoryEnvelope;
use App\Domain\Company\Company;
use App\Domain\People\Person;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomTimeline;
use Carbon\CarbonImmutable;

/**
 * Poslední zpráva v rozhovoru se zákazníkem v obalu s časem, jaký má historie místnosti v tahu zákazníka
 * ({@see HistoryEnvelope}), ne v samostatném tvaru (#795; zakladatel 16. 11. 2026: „Časy zpráv, bez nového nástroje“).
 * Bára ji uvidí tam, kde zákazníka už hledá před psaním; jestli je ticho „delší“, posoudí sama podle času,
 * žádný práh tu není. Zpráva, která k zákazníkovi nedošla a nedojde, se nepočítá ({@see RoomTimeline::before()}).
 * Ve firmě z `CompanyContext::run()` volajícího.
 *
 * TODO(#746): pravidlo pozdravu po tichu je jen věta v instrukci (`Modes/Tradesman`, popis `write_customer` v `TradesmanWriting`); případ do evalu.
 */
final readonly class LastMessage
{
    public function __construct(private RoomTimeline $timeline) {}

    /**
     * Obal poslední zprávy místnosti člověka a její stáří k okamžiku `$now` (počet celých dní a hodin, spočítaný
     * kódem, ať ticho nemusí model počítat z dat); prázdné pole, když člověk nemá místnost nebo zprávu.
     *
     * @return array{last_message?: array<string, mixed>, last_message_age?: array{days: int, hours: int}}
     */
    public function of(Person $person, CarbonImmutable $now): array
    {
        $room = RoomCustomer::roomIdOfPerson($person->id);
        $message = $room === null ? null : ($this->timeline->before($room, null, 1)[0] ?? null);
        if ($message === null) {
            return [];
        }
        $hours = max(0, (int) HistoryEnvelope::time($message->created_at)->diffInHours($now, absolute: false));

        return [
            'last_message' => HistoryEnvelope::of($message, Company::current()->timezone),
            'last_message_age' => ['days' => intdiv($hours, 24), 'hours' => $hours],
        ];
    }
}
