<?php

namespace App\Domain\Jobs\Finances;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Totals\ExactAmount;
use LogicException;

/**
 * Peníze zakázky do hlavičky detailu (#293, návrh 25b: „Nabídka 12 546 Kč“, „Zaplaceno 0 Kč“), do výpisu zakázek
 * a kapitol člověka (#1526), jen pro aplikaci.
 * Nabídka je součet přijatých nabídek, jinak naposledy založená z odeslaných ({@see JobQuote}),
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
     * @param  JobQuote|null  $quote  `null`, dokud žádná nabídka neodešla
     * @param  int  $paid  zaplaceno v haléřích CZK
     */
    private function __construct(public ?JobQuote $quote, public int $paid) {}

    /**
     * @throws Rejection když se součet nevejde do `bigint`
     * @throws LogicException když `$actor` není vlastník firmy
     */
    public static function of(Actor $actor, string $jobId): self
    {
        return self::ofJobs($actor, [$jobId])[$jobId];
    }

    /**
     * {@see self::of()} pro celou stránku zakázek naráz (výpis zakázek, kapitoly člověka): počet dotazů nezávisí na
     * počtu zakázek.
     *
     * @param  list<string>  $jobIds
     * @return array<string, self> podle ID zakázky, každá z `$jobIds`
     *
     * @throws Rejection když se součet nevejde do `bigint`
     * @throws LogicException když `$actor` není vlastník firmy
     */
    public static function ofJobs(Actor $actor, array $jobIds): array
    {
        if (! CompanyRoles::ownerActs($actor)) {
            throw new LogicException('Peníze zakázky čte jen vlastník firmy.');
        }
        $documents = DocumentBilling::issuedForJobs($jobIds);
        $allocated = DocumentBilling::allocated(array_map(fn (Document $document) => $document->id, $documents));
        $paid = [];
        foreach ($documents as $document) {
            $paid[(string) $document->job_id][] = $allocated[$document->id] ?? 0;
        }
        $quotes = JobQuote::ofJobs($jobIds, Company::current()->today());
        $money = [];
        foreach ($jobIds as $jobId) {
            $money[$jobId] = new self($quotes[$jobId] ?? null, ExactAmount::sum($paid[$jobId] ?? []));
        }

        return $money;
    }

    /**
     * Jak peníze ponese řádek zakázky a jak je čte odpověď API (`DrawerJobMoney`).
     *
     * @return array{quote: array{id: string, payable: int|null, state: string}|null, paid: int}
     */
    public function toArray(): array
    {
        return [
            'quote' => $this->quote === null ? null : ['id' => $this->quote->quoteId, 'payable' => $this->quote->payable, 'state' => $this->quote->state],
            'paid' => $this->paid,
        ];
    }
}
