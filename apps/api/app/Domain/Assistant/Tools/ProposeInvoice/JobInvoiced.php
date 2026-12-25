<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Documents\Billing\JobInvoicedNet;
use App\Domain\Jobs\Job;

/**
 * Co je na zakázce už vyfakturováno, jednou větou pro model u další faktury (#1506, UC-12 story #51; zakladatel
 * 27. 11. 2026: „Říct jednou větou“). Částku po dobropisech a počet vystavených faktur dává {@see JobInvoicedNet}. Jen
 * informace z kódu, žádné varování ani otázka. Zakázka bez vystavené faktury větu nemá. Volá se ve firmě tahu.
 */
final class JobInvoiced
{
    /** Samotný fakt, i pro volání, ze kterého faktura nevznikla. TODO(#746): změna textu pro model bez evalu. */
    private const string FACT = ' Na zakázce „%s“ je už vyfakturováno %s po dobropisech, vystavených faktur: %d.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string SAID = self::FACT.self::TELL;

    private const string TELL = ' Řekni to řemeslníkovi jednou větou; na nic se neptej, další faktura na zakázku je v pořádku.';

    /**
     * Věta o vyfakturovaném, nebo prázdný text. Doklad `$except` se nepočítá: obnovený tah po vystavení karty tak řekne
     * totéž, co původní tah.
     */
    public static function sentence(Job $job, ?string $except = null): string
    {
        $fact = self::fact($job, $except);

        return $fact === '' ? '' : $fact.self::TELL;
    }

    /** Kolik je na zakázce už vyfakturováno, bez pokynu, co s tím; prázdný text bez vystavené faktury. Doklad `$except` se nepočítá. */
    public static function fact(Job $job, ?string $except = null): string
    {
        $invoiced = JobInvoicedNet::of($job->id, $except);

        return $invoiced === null ? '' : sprintf(self::FACT, $job->title, $invoiced['after_credit_notes'], $invoiced['issued_invoices']);
    }
}
