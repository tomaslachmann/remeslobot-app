<?php

namespace App\Domain\Rules\Authorization;

use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\Scopes\ScopeTypes;

/**
 * Přesnost dohody: podle ní se skládají dohody různých druhů o témž cíli úkonu (ADR 0051; zakladatel 27. 12. 2026:
 * „Nemá to být přísnější, ale přesnější. Tzn pravidlo na člověka přebije generické pravidlo na lidi“, k zákazu firmy
 * proti povolení u člověka: „Přesnější vyhraje i tady“). Počítá se jen ze dvou údajů, které nese každá dohoda:
 * z rozsahu (pořadí dává registr {@see ScopeTypes}) a z oblasti (`params.topic`, vnoření dává
 * {@see MessageAreas::covering()}). Druh dohody ani typ rozsahu se nečte.
 */
final readonly class Precision
{
    public function __construct(private ScopeTypes $scopes, private MessageAreas $areas) {}

    /**
     * Je dohoda `$inner` rozsahem i oblastí uvnitř dohody `$outer`, a aspoň v jednom z nich užší?
     *
     * - Rozsah: konkrétnější typ, nebo týž rozsah. Dva různé rozsahy téhož typu (dvě skupiny) uvnitř sebe nejsou.
     * - Oblast: `$outer` je bez oblasti, o téže oblasti, nebo o širší, do které oblast `$inner` patří.
     * - Na témž rozsahu platí poslední slovo: užší oblast je přesnější, jen když je novější než širší („o penězích
     *   nepiš“ řečené po „nabídky připomínej sama“ drží i připomínky).
     */
    public function within(RuleInEffect $inner, RuleInEffect $outer): bool
    {
        if ($inner->scopeType === null || $outer->scopeType === null) {
            return false;
        }
        $area = AreaAgreements::topicOf($inner->params);
        $wider = AreaAgreements::topicOf($outer->params);
        if ($wider !== null && ($area === null || ! in_array($wider, $this->areas->covering($area), true))) {
            return false;
        }
        if ($inner->scopeType === $outer->scopeType) {
            return $inner->scopeId === $outer->scopeId && $area !== $wider
                && [$inner->validFrom?->format('Y-m-d\TH:i:s.u'), $inner->versionId] > [$outer->validFrom?->format('Y-m-d\TH:i:s.u'), $outer->versionId];
        }

        return $this->scopes->get($inner->scopeType)->specificity() > $this->scopes->get($outer->scopeType)->specificity();
    }

    /**
     * Důvody po srovnání přesnosti: dohoda, kterou u téhož cíle přebíjí přesnější dohoda s jiným hlasem, je označená
     * ({@see Reason::$overruled}) a o provedení nerozhoduje. Mezi různými cíli se nepřebíjí nic: tam platí přísnější.
     *
     * Nepřebíjí a není přebita dohoda, která o úkonu nemluví jistě ({@see self::certain()}).
     *
     * @param  list<Reason>  $reasons
     * @return list<Reason>
     */
    public function settle(Act $act, array $reasons): array
    {
        $voices = array_values(array_filter($reasons, fn (Reason $reason): bool => $reason->says !== null && $this->certain($act, $reason)));
        $beaten = fn (Reason $reason): bool => in_array($reason, $voices, true) && array_any(
            $voices,
            fn (Reason $rival): bool => $rival->target === $reason->target && $rival->says !== $reason->says && $this->within($rival->rule, $reason->rule),
        );

        return array_map(fn (Reason $reason): Reason => $beaten($reason) ? $reason->overruled() : $reason, $reasons);
    }

    /**
     * Mluví dohoda o úkonu jistě? Ne, když její oblast není oblastí úkonu ani tématem z kódu: pak se úkonu týká jen
     * přes téma, které určil model (ADR 0051, invariant 3). Povolení „nabídky připomínej“ nedokazuje, že vlastní text
     * je o nabídce.
     */
    private function certain(Act $act, Reason $reason): bool
    {
        $topic = AreaAgreements::topicOf($reason->rule->params);
        $about = array_merge(
            $act->area === null ? [] : $this->areas->covering($act->area),
            ...array_map($this->areas->covering(...), $act->trustedTopics() ?? []),
        );

        return $topic === null || in_array($topic, $about, true);
    }
}
