<?php

namespace App\Domain\Rules\Authorization;

use App\Domain\Actions\Rejection;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\EntityRef;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\Preview\AgreementPreview;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\RuleTargets;

/**
 * Kříží se dohody, které řemeslník teprve potvrzuje, s některou platnou nebo mezi sebou (#2470, #2538; zakladatel 29. 12. 2026: „Jednat, nebo se
 * ptát (Recommended)“)? Vlastní pravidlo nemá: zeptá se {@see Authorization}, jak by po zápisu rozhodla o úkonech Báry
 * v každé oblasti a u každého, koho se nová dohoda týká a platí pro něj některá dohoda. O druzích dohod ani typech
 * rozsahů neví nic. Střet ohlásí, jen když:
 *
 * - nová dohoda a ta druhá říkají opak a žádná není přesnější ({@see Precision::crosses()});
 * - obě řemeslník řekl; výchozí dohodu firmy ({@see RuleInEffect::isSpoken()}) ne;
 * - výsledek, tedy že se Bára zeptá, neříká už jedna ze dvou nových dohod sama;
 * - „jednej sama“ v tomhle jednom střetu by úkon opravdu pustilo. Jinak by se Bára ptala dál, ať řemeslník řekne cokoli.
 *
 * Ze stejných úkonů a cílů pozná i dohodu, která by nic nezměnila ({@see self::changesNothing()}).
 *
 * Dohody i rozsahy čte jednou, ať je úkonů kolikkoli. Ve firmě z `CompanyContext::run()` volajícího (RLS).
 */
final readonly class Crossings
{
    public function __construct(private RuleTargets $targets, private MessageAreas $areas, private Authorization $authorization, private Precision $precision) {}

    /**
     * Střety, které ve stavu `$then` zavedou nové dohody ({@see RulesInEffect::assuming()}), každý jednou, ať se projeví
     * u kolika úkonů chce: nová s platnou i dvě nové spolu. Pořadí nových dohod výsledek nemění.
     *
     * @param  list<Crossing>  $asked  střety, u kterých řemeslník už řekl „ptej se dál“: o těch se znovu neptá a úkon, který
     *                                 drží, žádná další odpověď nepustí
     * @return list<Crossing>
     */
    public function of(RulesInEffect $then, array $asked = []): array
    {
        $rules = $then->ranked();
        $new = $then->assumed();
        $targets = [];
        foreach ($new as $rule) {
            foreach ($this->concerned($rule, $rules) as $target) {
                $targets["{$target->target->entity->type}:{$target->target->entity->id}"] ??= $target;
            }
        }
        $crossings = [];
        foreach ($targets as $target) {
            foreach ($this->acts($target) as $act) {
                foreach ($this->crossed($new, $act, $target, $rules, $asked) as $crossing) {
                    $crossings[$crossing->key()] ??= $crossing;
                }
            }
        }

        return array_values($crossings);
    }

    /**
     * Nezměnila by dohoda `$rule` vedle platných `$rules` nic? Rozhodnutí o každém úkonu zůstane, jaké je, s žádnou
     * dohodou se nekříží tak, že by o tom měl řemeslník rozhodnout na kartě ({@see self::of()}), a k tomu buď
     * stejná už platí (`$same`), nebo nová sama říká jen to, co Bára dělá i bez dohod („zeptej se“, „odpovídej rovnou“).
     * Ostatní dohody karta nabídne, i když rozhodnutí nezmění: zákaz pro člověka má platit, i kdyby zákaz pro firmu
     * skončil. Dohoda, o které soudci nerozhodují (volná věta, časy, činnost), nic nemění, jen když stejná už platí.
     *
     * @throws Rejection dohodu by nešlo zapsat
     */
    public function changesNothing(AgreeRule $rule, RulesInEffect $rules, ?RuleInEffect $same): bool
    {
        // O čem řemeslník u stejné dohody už rozhodl, platí i pro zopakovanou.
        $settles = $same === null ? $rule->settles : [...$rule->settles, ...$rules->settledWith($same)];
        $then = $rules->assuming(new AgreeRule($rule->kind, $rule->scopeType, $rule->scopeId, $rule->canonicalSentence, $rule->origin, $rule->params, $rule->originRef, $rule->supersedes, $rule->ends, $settles));
        $new = array_last($then->assumed());
        if ($new === null || ($same === null && ! $this->saysTheDefault($new))) {
            return false;
        }
        $now = $rules->ranked();

        return ! $this->differ([...$this->concerned($new, $now), ...$this->shared($new, $now)], $now, $then->ranked())
            && ! array_any($this->of($then), fn (Crossing $crossing): bool => $crossing->involves($new));
    }

    /** Mluví dohoda `$new` o některém úkonu, a přitom o každém rozhodne sama stejně, jako kdyby žádná neplatila? */
    private function saysTheDefault(RuleInEffect $new): bool
    {
        $targets = $this->concerned($new, []);

        return ! $this->differ($targets, [], [$new])
            && array_any($targets, fn (RuleTarget $target): bool => array_any($this->everyAct($target), fn (Act $act): bool => $this->authorization->over($act, $target, [$new])->reasons !== []));
    }

    /**
     * Rozhodne se nad dohodami `$before` a `$after` o některém úkonu jinak?
     *
     * @param  list<RuleTarget>  $targets
     * @param  list<RuleInEffect>  $before
     * @param  list<RuleInEffect>  $after
     */
    private function differ(array $targets, array $before, array $after): bool
    {
        foreach ($targets as $target) {
            foreach ($this->everyAct($target) as $act) {
                [$was, $is] = [$this->authorization->over($act, $target, $before), $this->authorization->over($act, $target, $after)];
                if ($was->execution !== $is->execution || $was->inform !== $is->inform) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Kdo by mohl patřit do rozsahu nové dohody a zároveň do rozsahu jiné, který v něm neleží (zákazník ve dvou skupinách).
     * Jestli takový opravdu je, se nezjišťuje: karta navíc je menší chyba než zamlčená změna.
     *
     * @param  list<RuleInEffect>  $rules
     * @return list<RuleTarget>
     */
    private function shared(RuleInEffect $new, array $rules): array
    {
        $scope = fn (RuleInEffect $rule): EntityRef => new EntityRef((string) $rule->scopeType, (string) $rule->scopeId);
        [$own, $others] = [$this->targets->ofAll([$scope($new)])[0], $rules === [] ? [] : $this->targets->ofAll(array_map($scope, $rules))];

        return array_map(
            fn (RuleTarget $other): RuleTarget => new RuleTarget($own->target, [...$own->scopes, ...$other->scopes], $own->grantable && $other->grantable, false),
            array_values(array_filter($others, fn (RuleTarget $other): bool => ! $other->covers((string) $new->scopeType, (string) $new->scopeId))),
        );
    }

    /**
     * Cíle, u kterých se nová dohoda může s jinou potkat: její rozsah a rozsahy dohod, které leží v něm.
     *
     * @param  list<RuleInEffect>  $rules
     * @return list<RuleTarget>
     */
    private function concerned(RuleInEffect $new, array $rules): array
    {
        $entities = [];
        foreach ([$new, ...$rules] as $rule) {
            $entities["{$rule->scopeType}:{$rule->scopeId}"] ??= new EntityRef((string) $rule->scopeType, (string) $rule->scopeId);
        }

        return array_values(array_filter($this->targets->ofAll(array_values($entities)), fn (RuleTarget $target): bool => $target->covers((string) $new->scopeType, (string) $new->scopeId)));
    }

    /**
     * Co Bára sama v každé oblasti dělá: zpráva o ní i úkon, který nic neposílá, zprávy skutečných šablon s jiným tématem
     * ({@see MessageAreas::ofTemplates()}) a nakonec zpráva vlastními slovy, u které oblast jako téma určí jen model.
     *
     * @return iterable<Act>
     */
    private function acts(RuleTarget $target): iterable
    {
        foreach ($this->areas->names() as $area) {
            foreach (Effect::cases() as $effect) {
                yield new Act($effect, Initiator::Assistant, $area, $effect === Effect::Outward ? [new Topic($area, trusted: true)] : [], [$target->target], $this->areas->autonomySigned($area));
            }
        }
        foreach ($this->areas->ofTemplates() as ['area' => $area, 'topic' => $topic]) {
            if ($area !== $topic) {
                yield new Act(Effect::Outward, Initiator::Assistant, $area, [new Topic($topic, trusted: true)], [$target->target], $this->areas->autonomySigned($area));
            }
        }
        $own = $this->areas->ownTexts();
        foreach ($own === null ? [] : $this->areas->names() as $topic) {
            yield new Act(Effect::Outward, Initiator::Assistant, $own, [new Topic($topic, trusted: false)], [$target->target], $this->areas->autonomySigned((string) $own));
        }
    }

    /**
     * K tomu, co Bára dělá sama ({@see self::acts()}), i odpověď zákazníkovi, úkon oblasti s podpisem, který podpis nechce, a
     * zprávy s neznámým tématem: vlastními slovy bez označení a složená kódem bez šablony.
     *
     * @return list<Act>
     */
    private function everyAct(RuleTarget $target): array
    {
        $acts = iterator_to_array($this->acts($target), false);
        $unsigned = array_map(fn (Act $act): Act => new Act($act->effect, $act->initiator, $act->area, $act->topics, $act->targets), array_filter($acts, fn (Act $act): bool => $act->requiresSignedAgreement));

        $own = $this->areas->ownTexts();

        return [
            ...$acts,
            ...array_values($unsigned),
            new Act(Effect::Outward, Initiator::Customer, null, [], [$target->target]),
            new Act(Effect::Outward, Initiator::Assistant, $own, [], [$target->target], $own !== null && $this->areas->autonomySigned($own)),
            new Act(Effect::Outward, Initiator::Assistant, null, [], [$target->target]),
        ];
    }

    /**
     * Střety s některou z nových dohod `$new`, kvůli kterým by se Bára u úkonu `$act` ptala a po „jednej sama“ už ne. Drží-li
     * úkon víc střetů najednou, řemeslník rozhoduje o každém. Dvojici, o které už „jednej sama“ řekl, nevrátí: jinak by se
     * {@see AgreementPreview} ptal dokola.
     *
     * @param  list<RuleInEffect>  $new
     * @param  list<RuleInEffect>  $rules
     * @param  list<Crossing>  $asked
     * @return list<Crossing>
     */
    private function crossed(array $new, Act $act, RuleTarget $target, array $rules, array $asked): array
    {
        $decision = $this->authorization->over($act, $target, $rules);
        if ($decision->allowed()) {
            return [];
        }
        $isNew = fn (RuleInEffect $rule): bool => array_any($new, fn (RuleInEffect $each): bool => $each->versionId === $rule->versionId);
        $crossings = [];
        foreach ($decision->reasons as $allows) {
            foreach ($decision->reasons as $holds) {
                $known = $allows->allows() && $holds !== $allows && ($isNew($allows->rule) || $isNew($holds->rule)) && ! $allows->rule->settledWith($holds->rule) && $this->precision->crosses($allows, $holds);
                // „Novákovi piš sama, ale na ceny se ptej“: ve střetu dvou nových se Bára ptá, a přesně to jedna z nich říká.
                if ($known && $allows->rule->isSpoken() && $holds->rule->isSpoken() && ! ($allows->rule->saidWith($holds->rule) && $holds->says === Execution::RequireApproval)) {
                    $crossings[] = new Crossing($allows->rule, $holds->rule);
                }
            }
        }
        $open = array_values(array_filter($crossings, fn (Crossing $crossing): bool => ! array_any($asked, fn (Crossing $other): bool => $other->key() === $crossing->key())));
        if (! $this->lets($act, $target, $rules, $open)) {
            return [];
        }
        $needed = array_values(array_filter($open, fn (Crossing $crossing): bool => ! $this->lets($act, $target, $rules, array_filter($open, fn (Crossing $other): bool => $other !== $crossing))));

        return $needed === [] ? $open : $needed;
    }

    /**
     * Prošel by úkon, kdyby u střetů `$crossings` řemeslník řekl „jednej sama“?
     *
     * @param  list<RuleInEffect>  $rules
     * @param  array<Crossing>  $crossings
     */
    private function lets(Act $act, RuleTarget $target, array $rules, array $crossings): bool
    {
        $settled = array_map(fn (RuleInEffect $rule): RuleInEffect => array_reduce(
            array_filter($crossings, fn (Crossing $crossing): bool => $crossing->allows->versionId === $rule->versionId),
            fn (RuleInEffect $settled, Crossing $crossing): RuleInEffect => $settled->settling($crossing->holds),
            $rule,
        ), $rules);

        return $crossings !== [] && $this->authorization->over($act, $target, $settled)->allowed();
    }
}
