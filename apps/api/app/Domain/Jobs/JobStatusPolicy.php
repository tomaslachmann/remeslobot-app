<?php

namespace App\Domain\Jobs;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Events\EventLog;
use App\Domain\Jobs\Events\JobStatusChanged;

/**
 * Stavový automat zakázky (ADR 0014). Přechody jsou data, ne větvení: jádro se stavu jen
 * ptá, jestli je přechod povolený, jestli je stav koncový a jaký důvod uzavření k němu patří.
 *
 * Mezi stavy workflow jde přechod jen dopředu, ale přeskočení je povolené (jednodenní
 * zakázka může z „domluveno“ rovnou na „dokončeno“). Uzavření má vlastní tabulku: ztraceno
 * jen před domluvou, zrušeno až po domluvě. Uzavřená zakázka se mění ručně jen zpátky do stavu
 * před uzavřením ({@see self::reopenStatus()}, zakladatel 25. 11. 2026, #1574); automaticky ji otevře jen přechod,
 * který otevírat smí ({@see self::REOPENABLE}).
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
     * Uzavření: z kterých stavů a do kterého koncového stavu. Uzavřená zakázka se automaticky už nemění.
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
     * Uzavření, která automatický přechod s otevřením smí vrátit do workflow. Rozhodnutí zakladatele 13. 12. 2026
     * (#2050): nabídka poslaná nebo přijatá u ztracené nebo zrušené zakázky ji otevře, řemeslník o zakázku zjevně
     * znovu usiluje. Dokončená zakázka se tak neotevírá. Kam se otevře, říká {@see self::reopeningTarget()}.
     *
     * @var list<JobStatus>
     */
    private const array REOPENABLE = [JobStatus::Lost, JobStatus::Cancelled];

    /**
     * Důvody podle koncového stavu: ztraceno je „k dohodě nedošlo“, zrušeno „až po dohodě“.
     * Statistiky ztrát tak nepočítají zrušení a naopak. Omyl (`created_by_mistake`) patří oběma: omylem jde založit
     * poptávku i domluvenou zakázku, a do ztrát ani zrušení se nepočítá.
     *
     * @var array<string, list<CloseReason>>
     */
    private const array CLOSE_REASONS = [
        JobStatus::Lost->value => [CloseReason::CustomerRejected, CloseReason::CustomerUnresponsive, CloseReason::Price, CloseReason::Other, CloseReason::CreatedByMistake],
        JobStatus::Cancelled->value => [CloseReason::CustomerCancelled, CloseReason::CompanyCancelled, CloseReason::Other, CloseReason::CreatedByMistake],
    ];

    /**
     * Počáteční stav při založení rozhoduje podle toho, kdo zakázku zakládá, ne podle zdroje
     * (ten je jen informace o kanálu). Zakladatel: „zakazka muze vzniknout bez stavu quoted,
     * tak si vpodstate remeslnik importuje stare zakazky pres chat normalne“ a „ale ne od
     * zakaznika, pouze od uzivatele“. Že uživatel smí kterýkoli stav včetně koncových, je
     * výklad manažera projektu, ne výslovné rozhodnutí zakladatele.
     *
     * Uživatel firmy smí jakýkoli stav, i ze zákaznického vlákna: řemeslník sám i parťák, který
     * za něj jedná v rozhovoru (import starých zakázek přes chat). Kdo jedná za uživatele, říká
     * jediné místo, {@see Actor::actsForUser()}. Zákazník (`CustomerLink`), parťák v rozhovoru se
     * zákazníkem a ostatní aktéři jen poptávku.
     */
    public function allowsInitial(JobStatus $status, Actor $actor): bool
    {
        return $status === $this->initialStatus() || $actor->actsForUser();
    }

    /** Výchozí stav nové zakázky: první stav workflow. */
    public function initialStatus(): JobStatus
    {
        return self::ORDER[0];
    }

    /**
     * Automatický přechod: z otevřeného stavu jen dopředu, nebo uzavření podle tabulky. Přechod s otevřením
     * (`$reopening`) navíc smí vrátit uzavřenou zakázku z {@see self::REOPENABLE} do otevřeného stavu workflow.
     */
    public function allows(JobStatus $from, JobStatus $to, bool $reopening = false): bool
    {
        if ($this->isTerminal($from)) {
            return $reopening && in_array($from, self::REOPENABLE, true) && in_array($to, $this->openStatuses(), true);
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
     * stejné tabulky jako automatický přechod. Uzavřenou zakázku smí jen vrátit do stavu před
     * uzavřením `$reopenTo` ({@see self::reopenStatus()}); bez něj se nemění. Rozhodnutí zakladatele
     * 25. 11. 2026 v #1574: uzavřenou zakázku jde znovu otevřít větou řemeslníka, zakázka se vrátí do
     * stavu před uzavřením a v deníku zůstane obojí.
     */
    public function allowsOverride(JobStatus $from, JobStatus $to, ?JobStatus $reopenTo = null): bool
    {
        if ($this->isTerminal($from)) {
            return $reopenTo !== null && $to === $reopenTo;
        }

        return $from !== $to && (! $this->requiresCloseReason($to) || $this->allows($from, $to));
    }

    /**
     * Stav, do kterého se uzavřená zakázka `$job` vrátí: stav před posledním uzavřením z události změny stavu.
     * `null`, když zakázka uzavřená není, nebo uzavřená vznikla (převod staré zakázky) a stav před uzavřením nemá.
     * Čte ve firmě z `CompanyContext::run()`.
     */
    public function reopenStatus(Job $job): ?JobStatus
    {
        if (! $this->isTerminal($job->status)) {
            return null;
        }
        $closing = app(EventLog::class)->latest(JobStatusChanged::class, $job->id);
        if ($closing === null || ($closing->payload['status'] ?? null) !== $job->status->value) {
            return null;
        }
        $previous = $closing->payload['previous_status'] ?? null;
        $before = is_string($previous) ? JobStatus::tryFrom($previous) : null;

        return $before !== null && ! $this->isTerminal($before) ? $before : null;
    }

    /**
     * Kam vede přechod s otevřením do `$to` u zakázky `$job`: na vyšší ze stavu před uzavřením ({@see self::reopenStatus()})
     * a `$to`, aby zakázka otevřením nepropadla pod stav, který měla (rozhodnutí orchestrátora 16. 12. 2026, #2050).
     * Ztracená zakázka byla nanejvýš nabídnutá, takže se otevře na `$to`; zrušená domluvená nebo v práci zůstane, kde byla.
     * U otevřené zakázky je to `$to`.
     */
    public function reopeningTarget(Job $job, JobStatus $to): JobStatus
    {
        $before = $this->reopenStatus($job);

        return $before !== null && array_search($before, self::ORDER, true) > array_search($to, self::ORDER, true) ? $before : $to;
    }

    /**
     * Proč přechod z `$from` do `$to` neprošel: strojový kód pro odmítnutí akce. U uzavřené zakázky
     * se stavem před uzavřením `$reopenTo` říká, kam ji jde vrátit.
     */
    public function refusal(JobStatus $from, JobStatus $to, ?JobStatus $reopenTo = null): Rejection
    {
        if ($this->isTerminal($from) && $reopenTo !== null) {
            return new Rejection('status_reopen_only', 'Uzavřenou zakázku jde jen vrátit do stavu před uzavřením.', ['reopen_to' => $reopenTo->value]);
        }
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

    /** Je zakázka hotová, tedy v posledním stavu workflow (ne ztracená ani zrušená)? */
    public function isFinished(JobStatus $status): bool
    {
        return $status === self::ORDER[count(self::ORDER) - 1];
    }

    /** Pracuje se na zakázce, tedy je v posledním stavu workflow před dokončením? */
    public function isUnderway(JobStatus $status): bool
    {
        return $status === self::ORDER[count(self::ORDER) - 2];
    }

    /** Čím se otevřená zakázka ve stavu `$from` uzavře bez dokončení: před domluvou ztracená, po ní zrušená; uzavřená `null`. */
    public function closingStatus(JobStatus $from): ?JobStatus
    {
        return self::CLOSING[$from->value][0] ?? null;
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
