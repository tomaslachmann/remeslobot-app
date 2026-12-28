<?php

namespace App\Domain\Assistant\Tools\WriteCustomer\CardNote;

use App\Domain\Assistant\InitiatedMessage\Writing\BanRelease;
use App\Domain\Assistant\InitiatedMessage\Writing\OwnTextRuling;
use App\Domain\Jobs\Job;
use App\Domain\Rules\Authorization\Reason;

/**
 * Co karta se zněním vlastního textu řekne řemeslníkovi navíc (ADR 0051, #2537): kvůli kterým dohodám se Bára ptá
 * (scénář 12; zakladatel 27. 12. 2026: „Schvaluji (Recommended)“), a u zprávy, jejíž zakázku Bára jen navrhla a bez
 * které by dohody byly přísnější, i kterou zakázku myslí (zakladatel 27. 12. 2026: „Potvrdit na kartě (Recommended)“,
 * dovětek „Schvaluji (Recommended)“). Dohodu, která patří jiné zakázce než té, o které Bára píše, karta řekne i s její
 * zakázkou, ať ji řemeslník nečte jako dohodu o zakázce zprávy (zakladatel 27. 12. 2026: „Říct obě zakázky
 * (Recommended)“). Čte jedno rozhodnutí volání ({@see OwnTextRuling}), sám nic nepočítá. Karta, na kterou zpráva jde
 * z jiného důvodu (řemeslník ji chtěl vidět, okno zpráv), nic navíc neříká.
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

    /** Dohody jiné zakázky téhož zákazníka: `%1$s` je název té zakázky, `%2$s` věty jejích dohod jako u {@see self::ASKED}. */
    public const string ELSEWHERE = ' U zakázky %1$s jsme si řekli: %2$s';

    /** Zakázka zprávy za dohodami jiné zakázky ({@see self::ELSEWHERE}) místo {@see self::JOB}; `%s` je její název. */
    public const string ABOUT = ' Píšu o zakázce %s.';

    /**
     * Dovětek věty karty pro zprávu se zakázkou `$jobId`, o které dohody rozhodly `$ruling`; prázdný, když se Bára kvůli
     * dohodě neptá. Čte ve firmě z `CompanyContext::run()` volajícího (názvy zakázek).
     */
    public function of(OwnTextRuling $ruling, ?string $jobId): string
    {
        $named = $jobId !== null && $ruling->namesJob();
        // Dohodu jiné zakázky nese jen rozhodnutí bez potvrzené zakázky (`Reason::$scopeUncertain`): platí u té své.
        $elsewhere = fn (Reason $reason): bool => $named && $reason->scopeUncertain && $reason->rule->scopeId !== $jobId;
        $here = [];
        $others = [];
        foreach ($ruling->asking() as $reason) {
            if ($elsewhere($reason)) {
                $others[(string) $reason->rule->scopeId][] = $reason;
            } else {
                $here[] = $reason;
            }
        }
        $titles = $named ? self::titles([$jobId, ...array_keys($others)]) : [];
        $note = $here === [] ? '' : sprintf(self::ASKED, self::sentences($here));
        foreach ($others as $job => $reasons) {
            $note .= sprintf(self::ELSEWHERE, $titles[$job] ?? '', self::sentences($reasons));
        }

        $about = $titles[(string) $jobId] ?? null;

        return $note.($about === null ? '' : sprintf($others === [] ? self::JOB : self::ABOUT, $about));
    }

    /**
     * Dovětek karty, která se ptá jen na jednu zprávu proti dohodě „nikdy nezahajuj“ (scénář 24): zakázka, když dohoda
     * platí právě pro zakázku zprávy (scénář 23), jinak nic. Čte ve firmě volajícího.
     */
    public function ofRelease(BanRelease $release): string
    {
        $title = $release->jobId === null ? null : self::titles([$release->jobId])[$release->jobId] ?? null;

        return $title === null ? '' : sprintf(self::JOB, $title);
    }

    /**
     * @param  list<string>  $jobIds
     * @return array<string, string> název zakázky podle jejího ID
     */
    private static function titles(array $jobIds): array
    {
        return Job::query()->whereKey($jobIds)->get()->mapWithKeys(fn (Job $job): array => [$job->id => $job->title])->all();
    }

    /** @param  list<Reason>  $reasons */
    private static function sentences(array $reasons): string
    {
        return implode(' a ', array_unique(array_map(fn (Reason $reason): string => "„{$reason->rule->sentence}“", $reasons)));
    }
}
