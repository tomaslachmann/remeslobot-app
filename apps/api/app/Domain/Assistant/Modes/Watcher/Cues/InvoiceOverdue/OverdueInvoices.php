<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\InvoiceOverdue;

use App\Domain\Assistant\Modes\Watcher\Cues\Actions\WakeCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueActivity;
use App\Domain\Company\Persona\TradesmanAddress;

/**
 * Činnost „hlídání faktur po splatnosti“ (#2540): den po splatnosti se Bára nad fakturou sama zamyslí
 * ({@see InvoiceOverdueCues}); vypnutou zastaví stráž `switched_off` a porada ji ve složce
 * firmy nemá. Stav faktury je dál vidět u dokladu a na dotaz Bára odpoví. Dohodu zapnuto a vypnuto schválil zakladatel 31. 12. 2026 doslova, ostatní věty jsou podle jeho vzoru pro
 * všechny činnosti.
 */
final readonly class OverdueInvoices implements CueActivity
{
    public const string NAME = 'overdue_invoices';

    public function name(): string
    {
        return self::NAME;
    }

    /** Probuzení myšlení nemá oblast: „o penězích jednej sama“ povoluje zprávy a doklady, o hlídání nemluví. */
    public function action(): string
    {
        return WakeCue::class;
    }

    public function startsFrom(string $sourceRef): bool
    {
        return InvoiceOverdueCues::isSource($sourceRef);
    }

    public function sentence(bool $enabled): string
    {
        return $enabled ? 'Hlídej mi faktury po splatnosti.' : 'Faktury po splatnosti mi nehlídej.';
    }

    public function staysOff(bool $agreed): string
    {
        return $agreed ? 'Faktury po splatnosti ale dál hlídat nebudu, jak jsme se domluvili.' : 'Faktury po splatnosti ale dál hlídat nebudu.';
    }

    public function endedOff(TradesmanAddress $address): string
    {
        return $address->pick('Dohodu zruším. Faktury po splatnosti začnu hlídat, až mi řekneš.', 'Dohodu zruším. Faktury po splatnosti začnu hlídat, až mi řeknete.');
    }
}
