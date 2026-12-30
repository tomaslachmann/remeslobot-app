<?php

namespace App\Domain\Rooms\InboundRouting;

use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\JobChoice\JobChoice;
use App\Domain\Rooms\Outbound\Stops\StopPeople;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\Named;

/**
 * Směrování příchozí zprávy (#137): důvod, proč zpráva odesílatele patří do místnosti jiného člověka (kontaktní osoba
 * zakázky píše za zákazníka). Modul registruje doména, které vztah patří, pod {@see RoomsServiceProvider::INBOUND_ROUTES}.
 * Ptá se ho příjem každého kanálu, který odesílatele poznal podle čísla nebo adresy; adaptér, který člověka nebo
 * místnost určil sám ({@see IncomingMessage}), se nesměruje.
 */
interface InboundRoute extends Named
{
    /**
     * Volá se v `CompanyContext::run()` firmy, které zpráva přišla.
     *
     * @param  string  $authorPersonId  odesílatel po sloučení lidí
     * @return string|null čí je místnost; `null`, když modul odesílatele nesměruje nebo to není jednoznačné
     */
    public function roomPersonId(string $authorPersonId): ?string;

    /**
     * Zakázky víc zákazníků, mezi kterými se modul rozhodnout neumí, takže se Bára zeptá řemeslníka ({@see JobChoice}).
     * Prázdné, když {@see self::roomPersonId()} místnost určí, nebo se není na co ptát. Volá se ve firmě jako výš.
     *
     * @return list<string> v pořadí, v jakém je řemeslník uvidí
     */
    public function jobsToAsk(string $authorPersonId): array;

    /**
     * Zákazníci, za které `$personId` píše, všichni, i když by směrování jednoho neurčilo; drží zprávu jemu svými zákazy
     * ({@see StopPeople}). Volá se ve firmě jako výš.
     *
     * @return list<string>
     */
    public function customersOf(string $personId): array;
}
