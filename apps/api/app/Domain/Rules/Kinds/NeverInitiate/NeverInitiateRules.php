<?php

namespace App\Domain\Rules\Kinds\NeverInitiate;

use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTarget;

/**
 * Dohody „nikdy nezahajuj“ ({@see NeverInitiateKind}) pro ty, kdo je čtou: které o zahajované zprávě mluví
 * ({@see self::speaking()}, pro rozhodnutí o úkonu) a ve kterých oblastech model ví o zákazu ({@see self::areas()}).
 * Dohoda s oblastí mluví jen o zprávách té oblasti: „Panu Novákovi sama nepiš o penězích“ nepustí Novákovi zprávu o
 * termínu, když firma má „nikdy nezahajuj“. Čte ve firmě z `CompanyContext::run()` volajícího (RLS).
 */
final readonly class NeverInitiateRules
{
    public function __construct(private RulesInEffect $rules, private MessageAreas $areas) {}

    /**
     * Dohody z `$rules`, které mluví o zahajované zprávě s tématy `$topics`: bez oblasti, s oblastí tématu, u úzké
     * oblasti i s oblastí, do které patří. Bez témat (`null`) i s tématem mimo seznam oblastí (třeba přejmenovaná
     * oblast u zprávy ve frontě, review #1405 S1) je téma neznámé a o zprávě mluví každá (orchestrátor 22. 11. 2026:
     * „Při pochybnosti se zpráva zastaví“).
     *
     * @param  list<RuleInEffect>  $rules
     * @param  non-empty-list<string>|null  $topics
     * @return list<RuleInEffect>
     */
    public function speaking(array $rules, ?array $topics): array
    {
        if ($topics === null || ! array_all($topics, fn (string $topic): bool => in_array($topic, $this->areas->names(), true))) {
            return $rules;
        }
        $spoken = array_merge(...array_map($this->areas->covering(...), $topics));

        return array_values(array_filter($rules, fn (RuleInEffect $rule): bool => in_array(AreaAgreements::topicOf($rule->params), [null, ...$spoken], true)));
    }

    /**
     * Oblasti, ve kterých dohoda parťákovi zakazuje zahajovat zprávy pro `$target`, v pořadí registru.
     *
     * @return list<string>
     */
    public function areas(RuleTarget $target): array
    {
        $layers = $this->rules->layered(NeverInitiateKind::NAME, $target);

        return array_values(array_filter($this->areas->names(), fn (string $area): bool => (AreaAgreements::onTopics($layers, $this->areas->covering($area))->params['forbids'] ?? null) === true));
    }
}
