<?php

namespace App\Domain\Jobs\Finances;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Drawer\Records\Measure;
use App\Domain\Drawer\Records\Quotes\QuotesRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Quotes\SentQuotes;
use LogicException;

/**
 * Peníze zakázky do hlavičky detailu (#293, návrh 25b: „Nabídka 12 546 Kč“, „Zaplaceno 0 Kč“), jen pro aplikaci.
 * Nabídka je nejnovější odeslaná ({@see SentQuotes::newestOfJob()}, stejná jako v detailu termínu v kalendáři),
 * zaplaceno součet platných alokací na všechny vystavené faktury zakázky ({@see DocumentBilling::allocated()}):
 * stornovaná platba se nepočítá a dobropis přijaté peníze nemění. Faktura bez zakázky (ADR 0002) sem nepatří.
 * Částky jsou v haléřích s DPH, jak je nesou snímky dokladů.
 *
 * Finance vidí jen vlastník (zakladatel 9. 11. 2026): kdo vlastník není, dostane `LogicException`, volající ho má
 * zastavit dřív. Volá se v kontextu firmy.
 */
final class JobMoney
{
    /**
     * @return array{currency: string, quote: array{address: string, payable_hellers: int|null, state: string}|null, paid_hellers: int}
     *
     * @throws Rejection když se součet nevejde do `bigint`
     * @throws LogicException když `$actor` není vlastník firmy
     */
    public static function of(Actor $actor, string $jobId): array
    {
        if (! CompanyRoles::ownerActs($actor)) {
            throw new LogicException('Peníze zakázky čte jen vlastník firmy.');
        }
        $quote = SentQuotes::newestOfJob($jobId, Company::current()->today());
        $payable = $quote['revision']->totals['payable'] ?? null;
        $documents = array_map(fn (Document $document) => $document->id, DocumentBilling::issuedForJobs([$jobId]));

        return [
            'currency' => Measure::CZK,
            'quote' => $quote === null ? null : [
                'address' => (new RecordAddress(QuotesRecordKind::NAME, $quote['revision']->quote_id))->toString(),
                'payable_hellers' => is_int($payable) ? $payable : null,
                'state' => $quote['state'],
            ],
            'paid_hellers' => ExactAmount::sum(array_values(DocumentBilling::allocated($documents))),
        ];
    }
}
