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
 *
 * Cíl je zákazník s rolemi a skupinami, u zprávy se zakázkou i se zakázkou ({@see RuleTarget::forCustomer()}, #260 b2).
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
        $layers = $this->rules->layered(NeverInitiateKind::NAME, $target, $at);
        $candidates = $topic !== null && in_array($topic, $this->areas->names(), true) ? [$topic] : $this->areas->names();
        foreach ($candidates as $candidate) {
            $rule = AreaAgreements::onTopics($layers, $this->areas->covering($candidate));
            if ($rule !== null && $rule->params['forbids'] === true) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * Oblasti, ve kterých dohoda parťákovi zakazuje zahajovat zprávy pro `$target`, v pořadí registru, každá s dohodou,
     * která v ní zakazuje.
     *
     * @return array<string, RuleInEffect>
     */
    public function areas(RuleTarget $target): array
    {
        $layers = $this->rules->layered(NeverInitiateKind::NAME, $target);
        $forbidding = [];
        foreach ($this->areas->names() as $area) {
            $rule = AreaAgreements::onTopics($layers, $this->areas->covering($area));
            if ($rule !== null && $rule->params['forbids'] === true) {
                $forbidding[$area] = $rule;
            }
        }

        return $forbidding;
    }
}
