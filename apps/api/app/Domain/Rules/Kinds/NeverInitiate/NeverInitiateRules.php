<?php

namespace App\Domain\Rules\Kinds\NeverInitiate;

use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTarget;
use Carbon\CarbonInterface;

/**
 * Zakazuje dohoda „nikdy nezahajuj“ ({@see NeverInitiateKind}) zahajovanou zprávu pro cíl? Dohoda s oblastí mluví jen
 * o zprávách té oblasti, proto rozhodne nejkonkrétnější dohoda, která se na zprávu vztahuje: bez oblasti, nebo s oblastí
 * zprávy, u úzké oblasti i s oblastí, do které patří ({@see AreaAgreements::onTopics()}, #56). Konkrétnější dohoda jiné oblasti obecnější zákaz nezruší: „Panu
 * Novákovi sama nepiš o penězích“ nepustí Novákovi zprávu o termínu, když firma má „nikdy nezahajuj“. Zprávu bez známé oblasti (`null`) drží
 * každý zákaz: zakázaná je, když by byla zakázaná v kterékoli oblasti (orchestrátor 22. 11. 2026: „Při pochybnosti
 * se zpráva zastaví“). Čte ve firmě z `CompanyContext::run()` volajícího (RLS).
 */
final readonly class NeverInitiateRules
{
    public function __construct(private RulesInEffect $rules, private MessageAreas $areas) {}

    /**
     * Dohoda, která zahajovanou zprávu s tématem `$topic` pro `$target` zakazuje, nebo `null`. Téma `null` i oblast mimo
     * seznam (třeba přejmenovaná oblast u zprávy ve frontě, review #1405 S1) je neznámé: drží ho každý zákaz.
     */
    public function forbidding(RuleTarget $target, ?string $topic, ?CarbonInterface $at = null): ?RuleInEffect
    {
        return $this->forbiddingAmong($this->rules->layered(NeverInitiateKind::NAME, $target, $at), $topic === null ? null : [$topic])[0] ?? null;
    }

    /**
     * Všechny dohody z připravených vrstev cíle `$layers` (od nejkonkrétnější), které zprávu s tématy `$topics`
     * zakazují: za každé téma ta, která o něm rozhoduje. Bez témat (`null`) i s tématem mimo seznam oblastí ji drží
     * zákaz kterékoli oblasti. Vrací všechny, ne první: který z nich platí vedle dohod jiných druhů, skládá
     * `Authorization`, a obecný zákaz, který tam prohraje, nesmí zakrýt užší.
     *
     * @param  list<RuleInEffect>  $layers
     * @param  non-empty-list<string>|null  $topics
     * @return list<RuleInEffect>
     */
    public function forbiddingAmong(array $layers, ?array $topics): array
    {
        $known = $topics !== null && array_all($topics, fn (string $topic): bool => in_array($topic, $this->areas->names(), true));
        $forbidding = [];
        foreach ($known ? $topics : $this->areas->names() as $candidate) {
            $rule = AreaAgreements::onTopics($layers, $this->areas->covering($candidate));
            if ($rule !== null && $rule->params['forbids'] === true) {
                $forbidding[(string) $rule->versionId] = $rule;
            }
        }

        return array_values($forbidding);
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
