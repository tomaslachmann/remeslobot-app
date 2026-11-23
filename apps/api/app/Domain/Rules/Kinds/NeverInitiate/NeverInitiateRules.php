<?php

namespace App\Domain\Rules\Kinds\NeverInitiate;

use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTarget;
use Carbon\CarbonInterface;

/**
 * Zakazuje dohoda „nikdy nezahajuj“ ({@see NeverInitiateKind}) zahajovanou zprávu pro cíl? Dohoda s oblastí mluví jen
 * o zprávách té oblasti, proto rozhodne nejkonkrétnější dohoda, která se na zprávu vztahuje: bez oblasti, nebo s oblastí
 * zprávy ({@see RulesInEffect::layered()}). Konkrétnější dohoda jiné oblasti obecnější zákaz nezruší: „Panu
 * Novákovi sama nepiš o penězích“ nepustí Novákovi zprávu o termínu, když firma má „nikdy nezahajuj“. Zprávu bez známé oblasti (`null`) drží
 * každý zákaz: zakázaná je, když by byla zakázaná v kterékoli oblasti (orchestrátor 22. 11. 2026: „Při pochybnosti
 * se zpráva zastaví“). Čte ve firmě z `CompanyContext::run()` volajícího (RLS).
 *
 * TODO(#260): dohoda na rozsahu zakázky a skupiny (část b2, orchestrátor 22. 11. 2026). Cíl je zatím zákazník s rolemi
 * ({@see RuleTarget::forCustomer()}); zakázku nese jen zpráva, která o ní je, skupiny se zatím nepočítají.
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
            $rule = $this->decisive($layers, $candidate);
            if ($rule !== null && $rule->params['forbids'] === true) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * Nejkonkrétnější dohoda, která se na zprávu s tématem `$topic` vztahuje: bez tématu, nebo s tématem zprávy.
     *
     * @param  list<RuleInEffect>  $layers
     */
    private function decisive(array $layers, string $topic): ?RuleInEffect
    {
        foreach ($layers as $rule) {
            $ruleTopic = $rule->params['topic'] ?? null;
            if ($ruleTopic === null || $ruleTopic === $topic) {
                return $rule;
            }
        }

        return null;
    }
}
