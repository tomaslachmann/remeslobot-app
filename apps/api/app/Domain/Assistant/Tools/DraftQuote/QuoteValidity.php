<?php

namespace App\Domain\Assistant\Tools\DraftQuote;

use App\Domain\Assistant\Context\Dossier\DossierAgreements;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Company\Company;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Rules\RuleTarget;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

/**
 * Platnost verze nabídky z volání `draft_quote` (#1529; zakladatel 25. 11. 2026: „Bára se zeptá a zapamatuje
 * (Doporučeno)“). Počet dní `valid_days` posílá model z věty řemeslníka nebo z dohody o platnosti; kód z něj spočítá
 * poslední den platnosti od dneška firmy. Úprava bez `valid_days` platnost verze nechá, jen propadlou ne. Nová nabídka
 * (i úprava s propadlou platností) bez `valid_days` nevznikne: Bára dostane dohody, které pro zakázku platí ({@see DossierAgreements}), a když z nich platnost plyne,
 * pošle ji podle dohody bez ptaní; jinak se řemeslníka zeptá a nabídne dohodu pro příště (`propose_rule`). Dohodu
 * kód nečte ani nevykládá (ADR 0041). Volá se ve firmě tahu.
 */
final class QuoteValidity
{
    public const int MAX_DAYS = 365;

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string INVALID_DAYS = QuoteJob::NOT_DRAFTED.'valid_days musí být celý počet dní od 1 do 365.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string ASK = QuoteJob::NOT_DRAFTED.'nevím, na kolik dní nabídka platí, a dohoda o tom není. '
        .'Zeptej se řemeslníka, kolik dní nabídka platí, a nabídni mu, že si to uložíš jako dohodu pro příští nabídky (propose_rule). '
        .'Pak pošli draft_quote znovu se stejnými položkami (u úpravy i se stejným quote_id) a s valid_days.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string FROM_AGREEMENTS = QuoteJob::NOT_DRAFTED.'chybí valid_days, na kolik dní nabídka platí. '
        .'Když z dohod níž plyne, jak dlouho nabídky platí, pošli draft_quote znovu se stejnými položkami (u úpravy i se stejným quote_id) a s valid_days podle dohody a řemeslníka se neptej. '
        .'Když z nich neplyne, zeptej se ho a nabídni mu, že si to uložíš jako dohodu pro příští nabídky (propose_rule).';

    /**
     * Poslední den platnosti (`Y-m-d`) nebo `null` bez platnosti, jinak rada modelu.
     *
     * @param  QuoteRevision|null  $current  poslední verze upravované nabídky; `null` u nové
     */
    public static function of(mixed $days, LocalDate $today, Job $job, ?QuoteRevision $current, CarbonImmutable $now): string|null|ToolOutcome
    {
        if (is_int($days)) {
            return $days < 1 || $days > self::MAX_DAYS ? ToolOutcome::error(self::INVALID_DAYS) : (string) $today->plusDays($days);
        }
        // Propadlá platnost se do úpravy tiše nepřenese: Bára se zeptá jako u nové nabídky (review #1836 S1).
        if ($current !== null && ! $current->lapsedOn($today)) {
            return $current->valid_until;
        }
        $customer = Person::query()->find($job->customer_person_id);
        $company = Company::query()->findOrFail($job->company_id);
        $agreements = app(DossierAgreements::class)->of(RuleTarget::forCustomer($customer, $job->id), $now, $company->timezone);

        return ToolOutcome::error($agreements === null ? self::ASK : self::FROM_AGREEMENTS."\n\n".$agreements);
    }
}
