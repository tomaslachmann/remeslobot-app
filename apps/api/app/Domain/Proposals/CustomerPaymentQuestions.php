<?php

namespace App\Domain\Proposals;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Otázky řemeslníkovi „zákazník se ozval k platbě“ (#1522), jak je smí číst zbytek aplikace: připomínka platby, její
 * přeověření před odesláním a složka Hlídače se ptají tady a třídu obsahu karty neznají. Která karta je otázka na
 * platbu, drží obsah karty sám. Čte ve firmě volajícího.
 */
interface CustomerPaymentQuestions
{
    /** Téma předání, kterým Bára otázku na platbu zakládá; je to i téma rozhodnutí karty. */
    public const string TOPIC = 'payment';

    /** Pole obsahu otázky, které k tématu přidá modul tématu: jediná nezaplacená faktura zákazníka, nebo `null`. */
    public const string FIELD = 'payment';

    /** Čeká u zákazníka z místnosti `$roomId` (i ve sloučených) otázka na platbu na odpověď řemeslníka? */
    public function waitIn(string $roomId): bool;

    /**
     * Čekající otázky na platbu zákazníka z místnosti `$roomId` (i ve sloučených). Dotaz si volající seřadí sám.
     *
     * @return Builder<Proposal>
     */
    public function waitingIn(string $roomId): Builder;

    /** Vznikla u zákazníka z místnosti `$roomId` otázka na platbu od okamžiku `$since`, ať ji řemeslník mezitím vyřídil jakkoli? */
    public function raisedSince(string $roomId, DateTimeInterface $since): bool;

    /**
     * Na které otázky na platbu z místnosti `$roomId` (i sloučených) řemeslník odpověděl. Dotaz si volající omezí a
     * seřadí sám.
     *
     * @return Builder<Proposal>
     */
    public function answeredIn(string $roomId): Builder;

    /**
     * Byla poslední odpověď řemeslníka na otázku na platbu zákazníka z místnosti `$roomId` (i sloučených), že zákazník
     * zaplatil fakturu `$documentId`? Otázka, na kterou neodpověděl (čeká, nebo ji stáhl systém), se nepočítá.
     */
    public function lastConfirmedPaid(string $roomId, string $documentId): bool;

    /**
     * Kdy řemeslník na otázku na platbu faktury `$documentId` řekl „Zatím nepřipomínat“; `null`, když to není jeho poslední
     * odpověď o ní.
     */
    public function heldRemindersAt(string $documentId): ?CarbonImmutable;

    /**
     * Čekající otázky na platbu, které se ptají na fakturu `$documentId` (nesou ji jako jedinou nezaplacenou).
     *
     * @return Builder<Proposal>
     */
    public function waitingOn(string $documentId): Builder;
}
