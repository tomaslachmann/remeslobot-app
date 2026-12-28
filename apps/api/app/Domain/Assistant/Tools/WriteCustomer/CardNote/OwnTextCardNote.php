<?php

namespace App\Domain\Assistant\Tools\WriteCustomer\CardNote;

use App\Domain\Assistant\InitiatedMessage\Writing\OwnTextRuling;
use App\Domain\Jobs\Job;
use App\Domain\Rules\Authorization\Reason;

/**
 * Co karta se zněním vlastního textu řekne řemeslníkovi navíc (ADR 0051, #2537): kvůli kterým dohodám se Bára ptá
 * (scénář 12; zakladatel 27. 12. 2026: „Schvaluji (Recommended)“), a u zprávy, jejíž zakázku Bára jen navrhla a bez
 * které by dohody byly přísnější, i kterou zakázku myslí (zakladatel 27. 12. 2026: „Potvrdit na kartě (Recommended)“,
 * dovětek „Schvaluji (Recommended)“). Čte jedno rozhodnutí volání ({@see OwnTextRuling}), sám nic nepočítá. Karta, na
 * kterou zpráva jde z jiného důvodu (řemeslník ji chtěl vidět, okno zpráv), nic navíc neříká.
 */
final readonly class OwnTextCardNote
{
    /**
     * Za větou karty; `%s` jsou věty dohod v uvozovkách, spojené „a“. Věta dohody končí tečkou uvnitř uvozovek, další
     * za ně nepatří (zakladatel 27. 12. 2026: „Bez tečky za uvozovkou (Recommended)“).
     */
    public const string ASKED = ' Ptám se, protože jsme si řekli: %s';

    /** Zakázka, o které zpráva podle Báry je; `%s` je její název. */
    public const string JOB = ' Zakázka: %s.';

    /**
     * Dovětek věty karty pro zprávu se zakázkou `$jobId`, o které dohody rozhodly `$ruling`; prázdný, když se Bára kvůli
     * dohodě neptá. Čte ve firmě z `CompanyContext::run()` volajícího (název zakázky).
     */
    public function of(OwnTextRuling $ruling, ?string $jobId): string
    {
        $sentences = array_values(array_unique(array_map(fn (Reason $reason): string => "„{$reason->rule->sentence}“", $ruling->asking())));
        $job = $jobId !== null && $ruling->namesJob() ? Job::query()->find($jobId)?->title : null;

        return ($sentences === [] ? '' : sprintf(self::ASKED, implode(' a ', $sentences))).($job === null ? '' : sprintf(self::JOB, $job));
    }
}
