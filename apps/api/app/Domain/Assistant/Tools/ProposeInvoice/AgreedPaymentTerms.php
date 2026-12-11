<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Assistant\Tools\JobCustomerAgreements\JobCustomerAgreements;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use Carbon\CarbonImmutable;

/**
 * Lhůta splatnosti a způsob platby podle dohody u zákazníka (#1876, vzor platnosti nabídky `QuoteValidity`). Když
 * kód musel lhůtu nebo způsob platby doplnit sám (model je nepošle a čekající karta téže faktury je nenese,
 * {@see SaidPaymentTerms::$filled}) a pro zákazníka zakázky platí dohody ({@see JobCustomerAgreements}), faktura
 * nevznikne: Bára dostane dohody a hodnoty, které by kód doplnil, a pošle `propose_invoice` znovu s oběma výslovně,
 * podle dohody, nebo s vrácenými. Druhé volání má hodnoty řečené, takže dohod se znovu neptá. Kód dohodu nečte ani
 * nevykládá (ADR 0041). Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class AgreedPaymentTerms
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string FROM_AGREEMENTS = InvoiceJob::NOT_PROPOSED.'chybí due_days nebo payment_method. '
        .'Pošli propose_invoice znovu se stejnými argumenty a s due_days i payment_method: podle dohod níž, když z nich lhůta splatnosti nebo způsob platby plyne, a řekni řemeslníkovi, že je to podle dohody; '
        .'jinak %s.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string LAST_INVOICE = ' (z poslední faktury zákazníka; řekni to řemeslníkovi)';

    public function __construct(private JobCustomerAgreements $agreements) {}

    /** Rada modelu s dohodami zákazníka zakázky `$owner`, nebo zákazníka bez zakázky; `null`, když se faktura může založit s podmínkami `$terms`. */
    public function ask(SaidPaymentTerms $terms, Job|Person $owner, CarbonImmutable $at): ?ToolOutcome
    {
        if ($terms->filled === []) {
            return null;
        }
        $agreements = $owner instanceof Job ? $this->agreements->of($owner, $at) : $this->agreements->ofPerson($owner, $at);
        if ($agreements === null) {
            return null;
        }
        $fallback = implode(', ', $terms->filled).($terms->fromLastInvoice ? self::LAST_INVOICE : '');

        return ToolOutcome::error(sprintf(self::FROM_AGREEMENTS, $fallback)."\n\n".$agreements);
    }
}
