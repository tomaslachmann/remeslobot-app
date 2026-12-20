<?php

namespace App\Domain\Rooms\Channels;

use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\Named;

/**
 * Odeslání odchozí zprávy kanálem (výloha, SMS, e-mail s #38): modul v podsložce kanálu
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

    /**
     * Má odeslání kam zprávu pro `$recipient` poslat (SMS: číslo člověka; výloha: zákazník
     * v místnosti psal z výlohy)? Podle toho se kanál řemeslníkovi nabídne (#180).
     */
    public function reaches(Recipient $recipient): bool;

    /**
     * Adresa, na kterou odeslání zprávu pro `$recipient` pošle (SMS: číslo, e-mail: adresa), tou samou cestou, kterou
     * vybírá při odeslání; `null`, když kanál adresu nemá (výloha: zákazník je v relaci) nebo ji člověk nemá.
     * Ukazuje ji jen řemeslníkovi na kartě, nikdy zákazníkovi.
     */
    public function address(Recipient $recipient): ?string;
}
