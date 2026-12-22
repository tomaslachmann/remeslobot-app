<?php

namespace App\Domain\Jobs\Finances;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use LogicException;

/**
 * Peníze zakázky do hlavičky detailu (#293, návrh 25b: „Nabídka 12 546 Kč“, „Zaplaceno 0 Kč“), jen pro aplikaci.
 * Nabídka je naposledy založená z odeslaných ({@see SentQuotes::newestOfJob()}, stejná jako v detailu termínu v kalendáři),
 * zaplaceno součet platných alokací na všechny vystavené faktury zakázky ({@see DocumentBilling::allocated()}):
 * stornovaná platba se nepočítá a dobropis přijaté peníze nemění. Faktura bez zakázky (ADR 0002) sem nepatří.
 * Částky jsou v haléřích s DPH, jak je nesou snímky dokladů.
 *
 * Finance vidí jen vlastník (zakladatel 9. 11. 2026): kdo vlastník není, dostane `LogicException`, volající ho má
 * zastavit dřív. Volá se v kontextu firmy.
 */
final readonly class JobMoney
{
    /**
     * @param  array{revision: QuoteRevision, state: string}|null  $quote  naposledy založená z odeslaných nabídek: verze, kterou zákazník vidí, a stav, jak ho vidí
     * @param  int  $paid  zaplaceno v haléřích CZK
     */
    private function __construct(public ?array $quote, public int $paid) {}

    /**
     * @throws Rejection když se součet nevejde do `bigint`
     * @throws LogicException když `$actor` není vlastník firmy
     */
    public static function of(Actor $actor, string $jobId): self
    {
        if (! CompanyRoles::ownerActs($actor)) {
            throw new LogicException('Peníze zakázky čte jen vlastník firmy.');
        }
        $documents = array_map(fn (Document $document) => $document->id, DocumentBilling::issuedForJobs([$jobId]));

        return new self(
            SentQuotes::newestOfJob($jobId, Company::current()->today()),
            ExactAmount::sum(array_values(DocumentBilling::allocated($documents))),
        );
    }
}
