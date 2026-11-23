<?php

namespace App\Domain\Documents\Billing;

/**
 * Stav úhrady (CONTEXT: Stav úhrady): jak je na tom doklad nebo zakázka s penězi. Odvozuje se z vystavených
 * dokladů, alokací plateb a dobropisů ({@see DocumentBilling}), nikdy se nezapisuje. Částečně zaplacený doklad je dál
 * „k úhradě“ se zbytkem (tabulka testů #52); samostatný stav pro částečnou úhradu CONTEXT nemá.
 */
enum BillingState: string
{
    /** Nic k úhradě: koncept, dobropis (vlastní úhradu nemá), nebo zakázka bez vystaveného dokladu. */
    case None = 'none';

    /** K úhradě: zbývá zaplatit a splatnost ještě neuplynula. */
    case Payable = 'payable';

    /** Po splatnosti: zbývá zaplatit a den splatnosti už minul. */
    case Overdue = 'overdue';

    /** Uhrazeno: alokace a dobropisy pokryly celou částku k úhradě (i s přeplatkem). */
    case Paid = 'paid';

    /** Otevřený doklad čeká na peníze (doporučení z review #662: k úhradě nebo po splatnosti). */
    public function isOpen(): bool
    {
        return $this === self::Payable || $this === self::Overdue;
    }

    /**
     * Stav zakázky z jejích vystavených dokladů: dluh po splatnosti přebije cokoli, pak cokoli k úhradě; uhrazená
     * je zakázka, když jsou uhrazené všechny. Bez vystaveného dokladu nic.
     *
     * @param  list<self>  $documents
     */
    public static function ofJob(array $documents): self
    {
        foreach ([self::Overdue, self::Payable, self::Paid] as $state) {
            if (in_array($state, $documents, true)) {
                return $state;
            }
        }

        return self::None;
    }
}
