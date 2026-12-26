<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Invoice\Outdated;

use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Invoice\InvoiceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Rechecks\LostSupport\LostSupportNotice;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;

/**
 * Zpráva s částkami faktury (tvrzení {@see InvoiceClaim}) neodešla, protože se mezitím změnilo, kolik zbývá zaplatit
 * (platba, storno platby, dobropis): Bára to řekne řemeslníkovi u zákazníka (zakladatel 25. 12. 2026: „Stejně jako
 * u nabídky (Doporučeno)“). Když řemeslník platbu stornuje, zeptá se, jestli zprávu poslat (`ReturnedInvoice`).
 */
final readonly class OutdatedBalanceNotices implements Consumer
{
    /** Doplní číslo faktury a „znovu “ u opakovaného pokusu zprávy, o které se neví, jestli došla, jinak nic. */
    public const string CHANGED = 'Na faktuře %s se mezitím změnilo, kolik zbývá zaplatit, tak zákazníkovi zpráva s původní částkou %sneodešla. Napiš mi, co mu mám říct.';

    /** Totéž, když zpráva říká částky víc faktur. */
    public const string CHANGED_MORE = 'Na fakturách %s se mezitím změnilo, kolik zbývá zaplatit, tak zákazníkovi zpráva s původní částkou %sneodešla. Napiš mi, co mu mám říct.';

    public function __construct(private LostSupportNotice $notice) {}

    public function name(): string
    {
        return 'assistant.outdated_balance_notices';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        $this->notice->tell($event, InvoiceClaim::NAME, "outdated_balance:{$event->id}", function (array $claims, string $again): string {
            $numbers = Document::query()->whereKey(array_column($claims, 'invoice_id'))->orderBy('number')->get()->map(IssuedPayment::numberOf(...));

            return sprintf($numbers->count() > 1 ? self::CHANGED_MORE : self::CHANGED, $numbers->join(', ', ' a '), $again);
        });
    }
}
