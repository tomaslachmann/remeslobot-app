<?php

namespace App\Domain\Rooms\Channels;

use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\Named;

/**
 * Odeslání odchozí zprávy kanálem (SMS #37, e-mail #38, výloha): modul v podsložce kanálu
 * registrovaný pod {@see RoomsServiceProvider::TRANSPORTS} se jménem kanálu. Odchozí zprávy se
 * podle kanálu nevětví: zprávu kanálu bez registrovaného odeslání nechají čekat ve frontě.
 *
 * Volá se mimo transakci a nikdy dvakrát pro tentýž pokus bez dohledání: když poskytovatel
 * neodpoví (timeout), vrátí {@see DispatchResult::unknown()} a zpráva se dohledá přes
 * {@see self::lookup()}, ne pošle znovu.
 */
interface Transport extends Named
{
    public function send(OutgoingMessage $message): DispatchResult;

    /**
     * Dohledání u poskytovatele podle reference pokusu ({@see OutgoingMessage::$reference}):
     * odešla, neodešla, nebo se to pořád neví.
     */
    public function lookup(OutgoingMessage $message): DispatchResult;
}
