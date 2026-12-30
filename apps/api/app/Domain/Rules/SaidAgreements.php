<?php

namespace App\Domain\Rules;

use App\Domain\Jobs\Job;

/**
 * Věty platných dohod, jak je řemeslníkovi řekne karta (ADR 0051): dohodu jen jedné zakázky i s jejím názvem, ať ji nečte
 * jako dohodu o celém zákazníkovi (zakladatel 27. 12. 2026: „Říct obě zakázky (Recommended)“). Čte ve firmě volajícího.
 */
final class SaidAgreements
{
    /** `%s` jsou věty dohod v uvozovkách, spojené „a“; tečka je uvnitř uvozovek (zakladatel 27. 12. 2026: „Bez tečky za uvozovkou (Recommended)“). */
    public const string ASKED = ' Ptám se, protože jsme si řekli: %s';

    /** Dohody jedné zakázky: `%1$s` je název té zakázky, `%2$s` věty jejích dohod jako u {@see self::ASKED}. */
    public const string OF_JOB = ' U zakázky %1$s jsme si řekli: %2$s';

    /**
     * Věty s mezerou před každou: nejdřív dohody bez zakázky a zakázky `$about`, pak ostatní po zakázkách.
     *
     * @param  list<RuleInEffect>  $rules
     */
    public static function sentence(array $rules, ?string $about = null): string
    {
        $jobs = self::jobs($rules, $about);
        $here = array_filter($rules, fn (RuleInEffect $rule): bool => $rule->scopeType !== Job::ENTITY || $rule->scopeId === $about);
        $said = $here === [] ? '' : sprintf(self::ASKED, self::quoted($here));
        $found = $jobs === [] ? null : Job::query()->findMany(array_keys($jobs))->keyBy('id');
        foreach ($jobs as $id => $ofThis) {
            $said .= sprintf(self::OF_JOB, $found?->get($id)->title ?? '', self::quoted($ofThis));
        }

        return $said;
    }

    /**
     * Dohody `$rules` na zakázkách, bez zakázky `$about`, podle ID zakázky.
     *
     * @param  list<RuleInEffect>  $rules
     * @return array<string, non-empty-list<RuleInEffect>>
     */
    public static function jobs(array $rules, ?string $about = null): array
    {
        $jobs = [];
        foreach ($rules as $rule) {
            if ($rule->scopeType === Job::ENTITY && $rule->scopeId !== $about) {
                $jobs[(string) $rule->scopeId][] = $rule;
            }
        }

        return $jobs;
    }

    /** @param  array<int, RuleInEffect>  $rules */
    public static function quoted(array $rules): string
    {
        return implode(' a ', array_unique(array_map(fn (RuleInEffect $rule): string => "„{$rule->sentence}“", $rules)));
    }
}
