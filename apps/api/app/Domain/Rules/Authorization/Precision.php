<?php

namespace App\Domain\Rules\Authorization;

use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\Scopes\ScopeTypes;

/**
 * Přesnost dohody: jediný pojem, podle kterého se skládají dohody různých druhů (ADR 0051, invariant 6; zakladatel
 * 27. 12. 2026: „Nemá to být přísnější, ale přesnější. Tzn pravidlo na člověka přebije generické pravidlo na lidi“,
 * k zákazu firmy proti povolení u člověka: „Přesnější vyhraje i tady“). Počítá se jen ze dvou údajů, které nese každá
 * dohoda: z rozsahu (pořadí dává registr {@see ScopeTypes}) a z oblasti (`params.topic`, vnoření dává
 * {@see MessageAreas::covering()}). Druh dohody se nečte.
 *
 * Dohoda je přesnější, když je rozsahem i oblastí uvnitř druhé ({@see self::within()}). Pak platí ona a druhá o úkonu
 * nerozhodne ({@see self::settle()}). Kde žádná uvnitř druhé není (dohody se kříží), platí dál přísnější.
 *
 * Přesnější dohoda nepřebije:
 * - dohodu, která úkon drží jen z opatrnosti: u možné zakázky ({@see Reason::$scopeUncertain}, invariant 2) nebo proto,
 *   že téma vlastního textu určil model a neví se, jestli o její oblasti zpráva opravdu je (invariant 3). Stejně tak
 *   taková dohoda sama nic nepřebije: povolení „nabídky připomínej“ nedokazuje, že vlastní text je o nabídce;
 * - dohodu jiného z lidí úkonu: mezi různými lidmi platí přísnější.
 *
 * Zákaz, který si vyžádal zákazník („nepište mi“, „mluvím jen já“), dohoda není a sem se nedostane: výpust ho ověří
 * dřív (ADR 0051, „Co do `Authorization` nepatří“).
 */
final readonly class Precision
{
    public function __construct(private ScopeTypes $scopes, private MessageAreas $areas) {}

    /**
     * Je dohoda `$inner` rozsahem i oblastí uvnitř dohody `$outer`, a aspoň v jednom z nich užší?
     *
     * - Rozsah: konkrétnější typ (zakázka > člověk > skupina > role > firma), nebo týž rozsah. Dva různé rozsahy téhož
     *   typu (dvě skupiny) uvnitř sebe nejsou.
     * - Oblast: `$outer` je bez oblasti, o téže oblasti, nebo o širší, do které oblast `$inner` patří.
     * - Na témž rozsahu platí poslední slovo: užší oblast je přesnější, jen když je novější než širší („o penězích
     *   nepiš“ řečené po „nabídky připomínej sama“ drží i připomínky). Novější se pozná jako ve vrstvách dohod
     *   (`RulesInEffect`): podle začátku platnosti, při shodě podle ID verze.
     *
     * Výchozí věta bez dohody rozsah nemá a s ničím se neporovnává.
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
     * Hlasy druhů o úkonu `$act` po srovnání přesnosti: dohoda, kterou přebila přesnější dohoda jiného druhu, je
     * označená ({@see Reason::$overruled}) a o provedení nerozhoduje. Za druh pak mluví jeho první nepřebitá dohoda
     * s týmž hlasem; když žádná nezbyla, druh o provedení neříká nic.
     *
     * @param  list<Judgement>  $judgements
     * @return list<Judgement>
     */
    public function settle(Act $act, array $judgements): array
    {
        $voices = array_map(fn (Judgement $judgement): array => array_values(array_filter(
            [$judgement->reason, ...$judgement->others],
            fn (Reason $reason): bool => $reason->says !== null && ! $reason->overruled && $this->certain($act, $reason),
        )), $judgements);
        $settled = [];
        foreach ($judgements as $index => $judgement) {
            $rivals = array_merge(...array_values(array_diff_key($voices, [$index => true])));
            $beaten = fn (Reason $reason): bool => in_array($reason, $voices[$index], true) && array_any($rivals, fn (Reason $rival): bool => $rival->says !== $reason->says && $rival->personId === $reason->personId && $this->within($rival->rule, $reason->rule));
            $reasons = array_map(fn (Reason $reason): Reason => $beaten($reason) ? $reason->overruled() : $reason, [$judgement->reason, ...$judgement->others]);
            // Za druh mluví první dohoda, která říká totéž co dosud a přebitá není.
            $speaks = array_find_key($reasons, fn (Reason $reason): bool => $reason->says === $judgement->reason->says && ! $reason->overruled) ?? 0;
            $settled[] = new Judgement($reasons[$speaks], $judgement->inform, array_values(array_diff_key($reasons, [$speaks => true])));
        }

        return $settled;
    }

    /**
     * Mluví dohoda o úkonu jistě? Ne, když platí jen u možné zakázky, nebo když její oblast není oblastí úkonu ani
     * tématem z kódu: pak se úkonu týká jen přes téma, které určil model.
     */
    private function certain(Act $act, Reason $reason): bool
    {
        $topic = AreaAgreements::topicOf($reason->rule->params);
        $about = [
            ...($act->area === null ? [] : $this->areas->covering($act->area)),
            ...($act->topic === null || ! $act->topicTrusted ? [] : $this->areas->covering($act->topic)),
        ];

        return ! $reason->scopeUncertain && ($topic === null || in_array($topic, $about, true));
    }
}
