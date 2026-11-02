<?php

namespace App\Domain\Jobs;

/**
 * Stavový automat zakázky (ADR 0014). Přechody jsou data, ne větvení: jádro se stavu jen
 * ptá, jestli je přechod povolený, jestli je stav koncový a jaký důvod uzavření k němu patří.
 *
 * Mezi stavy workflow jde přechod jen dopředu, ale přeskočení je povolené (jednodenní
 * zakázka může z „domluveno“ rovnou na „dokončeno“). Uzavření má vlastní tabulku: ztraceno
 * jen před domluvou, zrušeno až po domluvě.
 */
final class JobStatusPolicy
{
    /** Pořadí stavů workflow; přechod je jen na vyšší pořadí. */
    private const array ORDER = [
        JobStatus::Enquiry,
        JobStatus::Quoted,
        JobStatus::Agreed,
        JobStatus::InProgress,
        JobStatus::Completed,
    ];

    /**
     * Uzavření: z kterých stavů a do kterého koncového stavu. Uzavřená zakázka se už nemění.
     *
     * @var array<string, list<JobStatus>>
     */
    private const array CLOSING = [
        JobStatus::Enquiry->value => [JobStatus::Lost],
        JobStatus::Quoted->value => [JobStatus::Lost],
        JobStatus::Agreed->value => [JobStatus::Cancelled],
        JobStatus::InProgress->value => [JobStatus::Cancelled],
        JobStatus::Completed->value => [],
        JobStatus::Lost->value => [],
        JobStatus::Cancelled->value => [],
    ];

    /**
     * Důvody podle koncového stavu: ztraceno je „k dohodě nedošlo“, zrušeno „až po dohodě“.
     * Statistiky ztrát tak nepočítají zrušení a naopak.
     *
     * @var array<string, list<CloseReason>>
     */
    private const array CLOSE_REASONS = [
        JobStatus::Lost->value => [CloseReason::CustomerRejected, CloseReason::CustomerUnresponsive, CloseReason::Price, CloseReason::Other],
        JobStatus::Cancelled->value => [CloseReason::CustomerCancelled, CloseReason::CompanyCancelled, CloseReason::Other],
    ];

    public function allows(JobStatus $from, JobStatus $to): bool
    {
        if ($this->isTerminal($from)) {
            return false;
        }

        $fromRank = array_search($from, self::ORDER, true);
        $toRank = array_search($to, self::ORDER, true);

        if ($fromRank !== false && $toRank !== false) {
            return $toRank > $fromRank;
        }

        return in_array($to, self::CLOSING[$from->value], true);
    }

    /**
     * Koncový je poslední stav workflow a oba stavy uzavření; odvozuje se z dat, ne z výčtu.
     */
    public function isTerminal(JobStatus $status): bool
    {
        $rank = array_search($status, self::ORDER, true);

        return $rank === false || $rank === count(self::ORDER) - 1;
    }

    public function requiresCloseReason(JobStatus $status): bool
    {
        return array_key_exists($status->value, self::CLOSE_REASONS);
    }

    /**
     * @return list<CloseReason>
     */
    public function closeReasons(JobStatus $status): array
    {
        return self::CLOSE_REASONS[$status->value] ?? [];
    }

    public function allowsCloseReason(JobStatus $status, CloseReason $reason): bool
    {
        return in_array($reason, $this->closeReasons($status), true);
    }

    /**
     * Stavy, které ještě nejsou uzavřené: otevřené zakázky člověka pro tah (#29).
     *
     * @return list<JobStatus>
     */
    public function openStatuses(): array
    {
        return array_values(array_filter(JobStatus::cases(), fn (JobStatus $status) => ! $this->isTerminal($status)));
    }
}
