<?php

namespace App\Domain\Rules\Kinds;

use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use Closure;

/**
 * Společná pravidla druhů vázaných na oblast ({@see MessageAreas}): „nikdy nezahajuj“ a samostatnost (#260, #1446).
 * Dohoda bez oblasti platí pro všechny oblasti. Na rozsahu platí v každé oblasti jedna dohoda (`EXCLUDE` nad
 * `rule_version_topic()`). Rozhoduje nejkonkrétnější vrstva, která o oblasti mluví ({@see self::onTopic()}).
 */
final class AreaAgreements
{
    /**
     * Oblast dohody, `null` bez oblasti. Uložený tvar je `topic` (v SQL `rule_version_topic()`). Druh, který ji z věty
     * bere jako `area` (samostatnost, jméno `topic` nese „nikdy nezahajuj“), ji tak čte i před ověřením.
     *
     * @param  array<mixed>  $params
     */
    public static function topicOf(array $params): ?string
    {
        $topic = $params['topic'] ?? $params['area'] ?? null;

        return is_string($topic) ? $topic : null;
    }

    /**
     * Z vrstev ({@see RulesInEffect::layered()}) první dohoda, která mluví o oblasti `$topic`: bez oblasti, nebo s touto
     * oblastí. Konkrétnější dohoda jiné oblasti obecnější dohodu nezruší.
     *
     * @param  list<RuleInEffect>  $layers
     */
    public static function onTopic(array $layers, string $topic): ?RuleInEffect
    {
        return array_find($layers, fn (RuleInEffect $rule): bool => self::overlap(self::topicOf($rule->params), $topic));
    }

    /**
     * Rozhodující dohoda z vrstev pro zprávu, o které mluví víc oblastí `$topics` od nejužší ({@see MessageAreas::covering()}):
     * první, která mluví o kterékoli z nich, jako u {@see self::onTopic()}; na témž rozsahu má přednost dohoda přímo
     * o nejužší („o penězích nepiš, ale nabídky připomínej“).
     *
     * @param  list<RuleInEffect>  $layers
     * @param  non-empty-list<string>  $topics
     */
    public static function onTopics(array $layers, array $topics): ?RuleInEffect
    {
        $first = array_find($layers, fn (RuleInEffect $rule): bool => array_any($topics, fn (string $topic): bool => self::overlap(self::topicOf($rule->params), $topic)));

        return $first === null || count($topics) === 1 ? $first : array_find(
            $layers,
            fn (RuleInEffect $rule): bool => $rule->scopeType === $first->scopeType && $rule->scopeId === $first->scopeId && self::topicOf($rule->params) === $topics[0],
        ) ?? $first;
    }

    /** Mluví dvě oblasti o téže věci? Dohoda bez oblasti mluví o všech. */
    public static function overlap(?string $one, ?string $other): bool
    {
        return $one === null || $other === null || $one === $other;
    }

    /**
     * Stejná oblast (i obě bez oblasti) se nahrazuje. Nová dohoda bez oblasti, která starší dohodě s oblastí dává
     * jinou hodnotu parametru `$value`, jí odporuje; ostatní platí vedle sebe.
     *
     * @param  array<mixed>  $new
     * @param  array<mixed>  $old
     */
    public static function relation(array $new, array $old, string $value): ?AgreementRelation
    {
        $topic = self::topicOf($new);
        if ($topic === self::topicOf($old)) {
            return AgreementRelation::Replaces;
        }

        return $topic === null && ($new[$value] ?? null) !== ($old[$value] ?? null) ? AgreementRelation::Contradicts : null;
    }

    /**
     * Platí nebo čeká mezi `$agreements` ({@see ChangesNothing::unchanged()}) dohoda, kterou by nová dohoda v oblasti
     * `$topic` na rozsahu konkrétnosti `$specificity` měnila? Tedy dohoda, která splní `$matches`, o téže oblasti, na
     * rozsahu stejně konkrétním nebo obecnějším. Konkrétnější rozsah by i tak rozhodl sám.
     *
     * @param  list<array{params: array<array-key, mixed>, specificity: int}>  $agreements
     * @param  Closure(array<array-key, mixed>): bool  $matches
     */
    public static function anyChanged(array $agreements, ?string $topic, int $specificity, Closure $matches): bool
    {
        foreach ($agreements as $agreement) {
            if ($matches($agreement['params']) && $agreement['specificity'] <= $specificity && self::overlap($topic, self::topicOf($agreement['params']))) {
                return true;
            }
        }

        return false;
    }
}
