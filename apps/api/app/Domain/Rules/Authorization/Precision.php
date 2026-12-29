<?php

namespace App\Domain\Rules\Authorization;

use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\Scopes\ScopeTypes;

/**
 * Jediné pravidlo, kterým se skládají dohody o témž cíli úkonu, ať jsou stejného druhu, nebo různých (ADR 0051;
 * zakladatel 27. 12. 2026: „Nemá to být přísnější, ale přesnější. Tzn pravidlo na člověka přebije generické pravidlo
 * na lidi“, k zákazu firmy proti povolení u člověka: „Přesnější vyhraje i tady“). Počítá se jen ze dvou údajů, které
 * nese každá dohoda: z rozsahu (pořadí dává registr {@see ScopeTypes}) a z oblasti (`params.topic`, vnoření dává
 * {@see MessageAreas::covering()}). Druh dohody ani typ rozsahu se nečte.
 *
 * - Dohoda, která je rozsahem i oblastí uvnitř druhé, ji přebíjí ({@see self::within()}).
 * - Kde žádná z dvojice uvnitř druhé není (konkrétnější rozsah se širší oblastí proti obecnějšímu rozsahu s užší
 *   oblastí, dvě skupiny, oblasti vedle sebe), je to střet a Bára se zeptá, i když jedna z nich je zákaz (zakladatel
 *   28. 12. 2026: „…při těhle případech se bára zeptá a my budeme mít nějaké “super” pravidlo na tyto případy mixu“).
 *   Střet rozhodne dohoda s předností ({@see RuleInEffect::$prevails}), ale jen s dohodami staršími než ona.
 * - Dohoda, která o úkonu nemluví jistě ({@see self::certain()}), se s jistými neskládá a nestřetává. Mezi sebou se
 *   takové dohody přebíjejí stejně, jen jejich zákaz se nepřebije nikdy („Téma od modelu drží každý zákaz“).
 * - Neskládá se nic u cíle, který povolení získat nemůže nebo je jen možný (hranice zákazníka, invariant 2).
 */
final readonly class Precision
{
    public function __construct(private ScopeTypes $scopes, private MessageAreas $areas) {}

    /**
     * Je dohoda `$inner` rozsahem i oblastí uvnitř dohody `$outer`?
     *
     * - Různý rozsah: konkrétnější typ rozsahu a oblast `$outer` je bez oblasti, táž, nebo širší, do které oblast
     *   `$inner` patří. Dohoda, jejíž druh mluví jen o zprávách, je uvnitř dohody o zprávách: „Novákovi sama nepiš“
     *   i „o penězích nepiš“ přebije firemní „zprávy piš sama“ ({@see Reason::$speaksOnlyOf}). Dva různé rozsahy téhož typu
     *   (dvě skupiny) uvnitř sebe nejsou.
     * - Týž rozsah: platí poslední slovo řemeslníka. Novější dohoda je uvnitř starší, když mluví o téže oblasti, o
     *   užší, nebo o širší („o penězích nepiš“ řečené po „nabídky připomínej sama“ drží i připomínky; „Nová nahradí
     *   starou“).
     */
    private function within(Reason $one, Reason $other): bool
    {
        [$inner, $outer] = [$one->rule, $other->rule];
        if ($inner->scopeType === null || $outer->scopeType === null) {
            return false;
        }
        $area = AreaAgreements::topicOf($inner->params);
        $wider = AreaAgreements::topicOf($outer->params);
        $inside = $wider === null || $wider === $one->speaksOnlyOf || ($area !== null && in_array($wider, $this->areas->covering($area), true));
        if ($inner->scopeType === $outer->scopeType) {
            return $inner->scopeId === $outer->scopeId
                && ($inside || $area === null || in_array($area, $this->areas->covering($wider), true))
                && self::later($inner, $outer);
        }

        return $inside && $this->scopes->get($inner->scopeType)->specificity() > $this->scopes->get($outer->scopeType)->specificity();
    }

    /**
     * Důvody po složení: dohoda, kterou u téhož cíle přebíjí dohoda s jiným hlasem, je označená
     * ({@see Reason::$overruled}) a nerozhoduje; dohody, které se střetly, jsou označené ({@see Reason::$conflicts}) a
     * Bára se zeptá. Mezi různými cíli se neskládá nic: tam platí přísnější.
     *
     * @param  list<Reason>  $reasons
     * @return list<Reason>
     */
    public function settle(Act $act, array $reasons): array
    {
        $settled = fn (Reason $reason): bool => $reason->target->grantable && ! $reason->target->possible;
        $sure = array_values(array_filter($reasons, fn (Reason $reason): bool => $settled($reason) && $this->certain($act, $reason)));
        $unsure = array_values(array_filter($reasons, fn (Reason $reason): bool => $settled($reason) && ! $this->certain($act, $reason)));
        $standing = array_values(array_filter($sure, fn (Reason $reason): bool => ! $this->beaten($reason, $sure)));
        $clashing = array_values(array_filter($standing, fn (Reason $reason): bool => array_any(self::rivals($reason, $standing), fn (Reason $rival): bool => self::opposed($rival, $reason))));

        return array_map(fn (Reason $reason): Reason => match (true) {
            ! $settled($reason) => $reason,
            in_array($reason, $unsure, true) => $reason->says !== Execution::Deny && $this->beaten($reason, $unsure) ? $reason->overruled() : $reason,
            ! in_array($reason, $standing, true) => $reason->overruled(),
            in_array($reason, $clashing, true) => $reason->conflicting(),
            default => $reason,
        }, $reasons);
    }

    /**
     * Přebíjí dohodu u jejího cíle některá z `$among`, která říká něco jiného a sama přebitá není? Přebitá dohoda už
     * nepřebíjí: povolení na zakázce zruší zákaz u člověka a s ním i to, co ten zákaz přebil. `$chain` hlídá kruh.
     *
     * @param  list<Reason>  $among
     * @param  list<Reason>  $chain
     */
    private function beaten(Reason $reason, array $among, array $chain = []): bool
    {
        return array_any(
            self::rivals($reason, $among),
            fn (Reason $rival): bool => (self::opposed($rival, $reason) || self::informsElse($rival, $reason))
                && $this->beats($rival, $reason)
                && ! in_array($rival, $chain, true)
                && ! $this->beaten($rival, $among, [...$chain, $reason]),
        );
    }

    /**
     * @param  list<Reason>  $among
     * @return list<Reason> ostatní dohody o témž cíli
     */
    private static function rivals(Reason $reason, array $among): array
    {
        return array_values(array_filter($among, fn (Reason $rival): bool => $rival->target === $reason->target && $rival !== $reason));
    }

    /**
     * Mluví dohoda o úkonu jistě? Ano, když je bez oblasti, o oblasti úkonu (i širší, do které patří), nebo o tématu
     * uvnitř oblasti úkonu. Jinak se úkonu týká jen přes téma odjinud (ADR 0051, invariant 3): povolení „nabídky
     * připomínej“ nedokazuje, že vlastní text ve zprávách je o nabídce. Taková dohoda smí úkon jen zpřísnit.
     */
    public function certain(Act $act, Reason $reason): bool
    {
        $topic = AreaAgreements::topicOf($reason->rule->params);
        // Téma, které určil kód (připomínka faktury je o penězích), je stejně jisté jako oblast.
        if ($topic !== null && array_any($act->topics, fn (Topic $spoken): bool => $spoken->trusted && in_array($topic, $this->areas->covering($spoken->name), true))) {
            return true;
        }
        if ($topic === null || $act->area === null) {
            return $topic === null;
        }

        return in_array($topic, $this->areas->covering($act->area), true)
            || (in_array($act->area, $this->areas->covering($topic), true) && array_any($act->topics, fn (Topic $spoken): bool => $spoken->name === $topic));
    }

    /**
     * Přebíjí dohoda `$one` dohodu `$other`: je uvnitř ní, nebo má přednost ve střetu s ní? Přednost rozhoduje jen nad
     * dohodami, které platily, když ji řemeslník dal. Co řekl později, je jeho poslední slovo: zase střet, a Bára se zeptá.
     */
    private function beats(Reason $one, Reason $other): bool
    {
        return $this->within($one, $other) || ($one->rule->prevails && self::later($one->rule, $other->rule) && ! $this->within($other, $one));
    }

    /** Řekl řemeslník dohodu `$one` později než `$other`? */
    private static function later(RuleInEffect $one, RuleInEffect $other): bool
    {
        return [$one->validFrom?->format('Y-m-d\TH:i:s.u'), $one->versionId] > [$other->validFrom?->format('Y-m-d\TH:i:s.u'), $other->versionId];
    }

    /** Říkají dvě dohody o provedení úkonu opak? Dohoda, která jen ruší zákaz, stojí proti zákazu a proti ničemu jinému. */
    public static function opposed(Reason $one, Reason $other): bool
    {
        if ($one->lifts || $other->lifts) {
            return ($one->lifts ? $other->says : $one->says) === Execution::Deny;
        }

        return $one->says !== null && $other->says !== null && $one->says !== $other->says;
    }

    private static function informsElse(Reason $one, Reason $other): bool
    {
        return $one->inform !== null && $other->inform !== null && $one->inform !== $other->inform;
    }
}
