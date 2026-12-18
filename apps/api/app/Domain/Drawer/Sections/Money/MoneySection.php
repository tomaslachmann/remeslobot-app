<?php

namespace App\Domain\Drawer\Sections\Money;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\Invoices\InvoicesRecordKind;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Sections\Section;

/**
 * Přihrádka Peníze (vize 5.7, návrh 10c): souhrn měsíce, kdo dluží a co přišlo naposledy ({@see Money}, #293).
 * Na dlaždici je počet otevřených faktur, tedy k úhradě nebo po splatnosti. Kdo faktury číst nesmí (hranice
 * registru druhů, jako u {@see Money}), dostane dlaždici bez údaje.
 */
final readonly class MoneySection implements Section
{
    public function __construct(private RecordKinds $kinds) {}

    public function name(): string
    {
        return 'money';
    }

    public function count(Actor $actor): ?int
    {
        return $this->kinds->refusal(InvoicesRecordKind::NAME, $actor) === null
            ? count(IssuedInvoices::of(Company::current()->today())->open())
            : null;
    }
}
