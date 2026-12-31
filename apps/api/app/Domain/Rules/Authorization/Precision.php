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
 *   Řekl-li řemeslník u střetu té dvojice „jednej sama“ ({@see RuleInEffect::settledWith()}), platí ta, která povoluje.
 *   Jiné dohody, i když se kříží stejně, tím nepadají.
 * - Dohoda, která o úkonu nemluví jistě ({@see self::certain()}, {@see self::vouched()}), se s jistými neskládá. Mezi sebou se
 *   takové dohody přebíjejí stejně, jen jejich zákaz se nepřebije nikdy („Téma od modelu drží každý zákaz“). Nejisté
 *   „zeptej se“ pustí jisté povolení, u jehož střetu s ním řemeslník řekl „jednej sama“; dokud to neřekl, karta zprávy
 *   střet jmenuje ({@see self::crossesByTopic()}, #2470).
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
     *   užší, nebo o širší („Nová nahradí starou“). Širší zákaz ale užší povolení, které řemeslník řekl, mlčky nezruší:
     *   „o penězích nepiš“ po „nabídky připomínej sama“ je střet (#2548; zakladatel 30. 12. 2026: „Ano, zeptat se
     *   (Recommended)“). Výchozí povolení firmy zruší.
     * - Týž rozsah a řečené najednou ({@see RuleInEffect::saidWith()}): pozdější slovo není, přednost má jen užší oblast
     *   („ve všem jednej sama, ale u peněz se ptej“). Jinak je to střet, ať je řekl v kterémkoli pořadí (#2538).
     */
    private function within(Reason $one, Reason $other): bool
    {
        [$inner, $outer] = [$one->rule, $other->rule];
        if ($inner->scopeType === null || $outer->scopeType === null) {
            return false;
        }
        $inside = $this->coveredBy($one, $other);
        if ($inner->scopeType === $outer->scopeType && $inner->scopeId === $outer->scopeId && $inner->saidWith($outer)) {
            return $inside && ! $this->coveredBy($other, $one);
        }
        if ($inner->scopeType === $outer->scopeType) {
            return $inner->scopeId === $outer->scopeId
                && ($inside || ($this->topicWithin($outer, $inner) && ! self::bansWhatWasAllowed($one, $other)))
                && self::later($inner, $outer);
        }

        return $inside && $this->scopes->get($inner->scopeType)->specificity() > $this->scopes->get($outer->scopeType)->specificity();
    }

    /** Je oblast dohody `$one` táž jako oblast `$other`, nebo uvnitř ní? Rozsah ani čas se nečtou. */
    private function coveredBy(Reason $one, Reason $other): bool
    {
        return $this->topicWithin($one->rule, $other->rule) || AreaAgreements::topicOf($other->rule->params) === $one->speaksOnlyOf;
    }

    /** Patří oblast dohody `$rule` pod oblast dohody `$wider`? Pod dohodu bez oblasti patří každá. */
    private function topicWithin(RuleInEffect $rule, RuleInEffect $wider): bool
    {
        [$area, $around] = [AreaAgreements::topicOf($rule->params), AreaAgreements::topicOf($wider->params)];

        return $around === null || ($area !== null && in_array($around, $this->areas->covering($area), true));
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
        $reasons = array_map(fn (Reason $reason): Reason => $this->certain($act, $reason) || self::vouched($reason, $reasons) ? $reason : $reason->unsure(), $reasons);
        $sure = array_values(array_filter($reasons, fn (Reason $reason): bool => $settled($reason) && ! $reason->unsure));
        $unsure = array_values(array_filter($reasons, fn (Reason $reason): bool => $settled($reason) && $reason->unsure));
        $standing = array_values(array_filter($sure, fn (Reason $reason): bool => ! $this->beaten($reason, $sure)));
        $released = array_values(array_filter($unsure, fn (Reason $reason): bool => $reason->says !== Execution::Deny
            && ($this->beaten($reason, $unsure) || array_any(self::rivals($reason, $standing), fn (Reason $rival): bool => $rival->rule->settledWith($reason->rule) && self::opposed($rival, $reason) && $this->beats($rival, $reason)))));
        $live = [...$standing, ...array_filter($unsure, fn (Reason $reason): bool => ! in_array($reason, $released, true))];
        $clashing = array_values(array_filter($standing, fn (Reason $reason): bool => array_any(self::rivals($reason, $standing), fn (Reason $rival): bool => self::opposed($rival, $reason))));

        return array_map(fn (Reason $reason): Reason => match (true) {
            ! $settled($reason) => $reason,
            ! in_array($reason, $live, true) => $reason->overruled(),
            in_array($reason, $clashing, true) || array_any(self::rivals($reason, $live), fn (Reason $rival): bool => $this->crossesByTopic($reason, $rival)) => $reason->conflicting(),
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
    private function certain(Act $act, Reason $reason): bool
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
     * Smí nejisté povolení (téma určil model) úkon pustit? Jen když ho drží samá „zeptej se“ a řemeslník u každého z nich
     * ve střetu s tímhle povolením řekl „jednej sama“ (scénář 46; zakladatel 30. 12. 2026: „Ano, ať píše sama
     * (Recommended)“). Zákaz odhad tématu neuvolní nikdy. „Zeptej se“, o kterém
     * takhle nerozhodl, drží, jen když o zprávě mluví: „u peněz se ptej“ nezachytí zprávu o penězích, kterou model označil
     * za termín. To riziko rozhodnutí přijímá.
     *
     * @param  list<Reason>  $reasons
     */
    private static function vouched(Reason $reason, array $reasons): bool
    {
        $holding = array_filter(self::rivals($reason, $reasons), fn (Reason $rival): bool => $rival->says?->stricterThan(Execution::Allow) === true);

        return $reason->says === Execution::Allow && $holding !== []
            && array_all($holding, fn (Reason $rival): bool => $rival->says !== Execution::Deny && $rival->rule->settledWith($reason->rule));
    }

    /** Přebíjí dohoda `$one` dohodu `$other`: je uvnitř ní, nebo v jejich střetu povoluje a řemeslník řekl „jednej sama“? */
    private function beats(Reason $one, Reason $other): bool
    {
        return $this->within($one, $other)
            || ($one->rule->settledWith($other->rule) && $one->allows() && ! $this->within($other, $one));
    }

    /** Říkají dohody opak a žádná není uvnitř druhé? */
    public function crosses(Reason $one, Reason $other): bool
    {
        return self::opposed($one, $other) && ! $this->within($one, $other) && ! $this->within($other, $one);
    }

    /**
     * Kříží se povolení se „zeptej se“ tak, že aspoň o jednom z nich rozhodlo téma, které určil model? Provedení to nemění
     * (Bára se ptá i tak), jen to karta zprávy řekne. Výchozí povolení firmy ne: řemeslník ho neřekl, takže si neodporuje.
     * Ani dvojice, kterou už řemeslník vyřešil: text pak drží jiná dohoda.
     */
    private function crossesByTopic(Reason $one, Reason $other): bool
    {
        [$allows, $asks] = $one->allows() ? [$one, $other] : [$other, $one];

        return ($one->unsure || $other->unsure) && $allows->says === Execution::Allow && $asks->says === Execution::RequireApproval
            && $allows->rule->isSpoken() && ! $allows->rule->settledWith($asks->rule) && $this->crosses($allows, $asks);
    }

    /** Je `$one` zákaz a `$other` povolení, které řemeslník řekl? */
    private static function bansWhatWasAllowed(Reason $one, Reason $other): bool
    {
        return $one->says === Execution::Deny && $other->says === Execution::Allow && $other->rule->isSpoken();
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
