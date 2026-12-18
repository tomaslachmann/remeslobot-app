<?php

namespace App\Domain\Drawer\Sections\Money;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Drawer\Entry\SectionTile;
use App\Domain\Drawer\Records\Invoices\InvoicesRecordKind;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Sections\TiledSection;
use App\Support\Logging\SafeLog;
use LogicException;

/**
 * Přihrádka Peníze (vize 5.7, návrh 10c): souhrn měsíce, kdo dluží a co přišlo naposledy ({@see Money}, #293).
 * Na dlaždici je počet otevřených faktur (`count`, tedy k úhradě nebo po splatnosti) a v `figures` dlužná částka
 * `owed` (zbývá zaplatit na všech otevřených fakturách, v haléřích s DPH, stejná částka jako u kdo dluží, {@see Debtors})
 * a počet faktur po splatnosti `overdue_count` (zakladatel 18. 12. 2026: „Částka, tečka jen po splatnosti“). Čte
 * se jednou ({@see IssuedInvoices}). Kdo faktury číst nesmí (hranice registru druhů, jako u {@see Money}), dostane
 * dlaždici bez údaje.
 */
final readonly class MoneySection implements TiledSection
{
    /** Dlužná částka v haléřích, jméno v {@see SectionTile::$figures}. */
    public const string OWED = 'owed';

    /** Počet faktur po splatnosti, jméno v {@see SectionTile::$figures}. */
    public const string OVERDUE_COUNT = 'overdue_count';

    public function __construct(private RecordKinds $kinds) {}

    public function name(): string
    {
        return 'money';
    }

    public function count(Actor $actor): ?int
    {
        return $this->tile($actor)->count;
    }

    public function tile(Actor $actor): SectionTile
    {
        if ($this->kinds->refusal(InvoicesRecordKind::NAME, $actor) !== null) {
            return new SectionTile($this->name(), null);
        }
        $invoices = IssuedInvoices::of(Company::current()->today());
        $count = count($invoices->open());

        try {
            $figures = [self::OWED => $invoices->owed(), self::OVERDUE_COUNT => count($invoices->in(BillingState::Overdue))];
        } catch (Rejection $rejection) {
            // Poškozená data (součet se nevejde do bigint) nesmí shodit celý šuplík: dlaždice zůstane s počtem a bez částky.
            // Rejection se při HTTP požadavku nehlásí (odpověď řemeslníkovi), tady je to chyba dat, proto se obalí.
            SafeLog::report(new LogicException('Dlužná částka se nevešla do bigint: '.$rejection->getMessage(), previous: $rejection));
            $figures = [];
        }

        return new SectionTile($this->name(), $count, $figures);
    }
}
