<?php

namespace App\Domain\Jobs;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Rejection;

/**
 * Stavový automat zakázky (ADR 0014). Přechody jsou data, ne větvení: jádro se stavu jen
 * ptá, jestli je přechod povolený, jestli je stav koncový a jaký důvod uzavření k němu patří.
 *
 * Mezi stavy workflow jde přechod jen dopředu, ale přeskočení je povolené (jednodenní
 * zakázka může z „domluveno“ rovnou na „dokončeno“). Uzavření má vlastní tabulku: ztraceno
 * jen před domluvou, zrušeno až po domluvě.
 *
 * Všechna pravidla o tom, kam zakázka smí (založení, automatický přechod, ruční přepis),
 * jsou tady; akce se jen ptají a odmítnutí přebírají z {@see self::refusal()}.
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

    /**
     * Počáteční stav při založení rozhoduje podle toho, kdo zakázku zakládá, ne podle zdroje
     * (ten je jen informace o kanálu). Zakladatel: „zakazka muze vzniknout bez stavu quoted,
     * tak si vpodstate remeslnik importuje stare zakazky pres chat normalne“ a „ale ne od
     * zakaznika, pouze od uzivatele“. Že uživatel smí kterýkoli stav včetně koncových, je
     * výklad manažera projektu, ne výslovné rozhodnutí zakladatele.
     *
     * Uživatel firmy (`Tradesman`) smí jakýkoli stav, i ze zákaznického vlákna. Zákazník
     * (`CustomerLink`) a ostatní aktéři jen poptávku. Asistent zatím také jen poptávku:
     * `Actor` dnes nerozliší tah za uživatele v chatu s parťákem od zákaznického rozhovoru;
     * rozlišení přinese #104 a pak se asistent za uživatele přidá sem.
     *
     * @var list<ActorKind>
     */
    private const array USER_ACTORS = [ActorKind::Tradesman];

    public function allowsInitial(JobStatus $status, Actor $actor): bool
    {
        return $status === $this->initialStatus() || in_array($actor->kind, self::USER_ACTORS, true);
    }

    /** Výchozí stav nové zakázky: první stav workflow. */
    public function initialStatus(): JobStatus
    {
        return self::ORDER[0];
    }

    /**
     * Automatický přechod: z otevřeného stavu jen dopředu, nebo uzavření podle tabulky.
     */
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
     * Ruční přepis: smí i dozadu (oprava omylu), ne na tentýž stav a uzavření jen podle
     * stejné tabulky jako automatický přechod.
     *
     * Otevřená otázka zakladatele Q39 („ruční změna vždy možná“): zatím platí zákaz ruční
     * změny koncového stavu z #145. Kdyby zakladatel rozhodl jinak, mění se jen první
     * podmínka tady a unit dataset.
     */
    public function allowsOverride(JobStatus $from, JobStatus $to): bool
    {
        return ! $this->isTerminal($from)
            && $from !== $to
            && (! $this->requiresCloseReason($to) || $this->allows($from, $to));
    }

    /**
     * Proč přechod z `$from` do `$to` neprošel: strojový kód pro odmítnutí akce.
     */
    public function refusal(JobStatus $from, JobStatus $to): Rejection
    {
        if ($this->isTerminal($from)) {
            return new Rejection('status_final', 'Uzavřená zakázka už nemění stav.');
        }
        if ($from === $to) {
            return new Rejection('status_unchanged', 'Zakázka už tenhle stav má.');
        }

        return new Rejection('status_transition_not_allowed', 'Tenhle přechod stavu zakázky není povolený.', [
            'from' => $from->value,
            'to' => $to->value,
        ]);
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
