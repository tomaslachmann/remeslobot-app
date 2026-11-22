<?php

namespace App\Domain\Rules\Kinds\NeverInitiate;

use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTarget;
use Carbon\CarbonInterface;

/**
 * Zakazuje dohoda „nikdy nezahajuj“ ({@see NeverInitiateKind}) zahajovanou zprávu pro cíl? Dohoda s oblastí mluví jen
 * o zprávách té oblasti, proto rozhodne nejkonkrétnější dohoda, která se na zprávu vztahuje: bez oblasti, nebo s oblastí
 * zprávy ({@see RulesInEffect::layered()}). Konkrétnější dohoda jiné oblasti obecnější zákaz nezruší: „Tchánovi
 * nepřipomínej“ (oblast zpráv) nepustí tchánovi termín, když firma má „nikdy nezahajuj“. Neutrální zpráva (šablona
 * bez oblasti, vlastní text po kontrole) oblast nemá a rozhodne o ní jen dohoda bez oblasti. Čte ve firmě
 * z `CompanyContext::run()` volajícího (RLS).
 *
 * TODO(#260): dohoda na rozsahu zakázky. Zpráva zákazníkovi zakázku nenese, cíl je zákazník s rolemi; jak zakázkovou
 * dohodu na zprávu vztáhnout, je otázka v PR části b1.
 */
final readonly class NeverInitiateRules
{
    public function __construct(private RulesInEffect $rules) {}

    /** Dohoda, která zahajovanou zprávu oblasti `$area` (`null` = neutrální) pro `$target` zakazuje, nebo `null`. */
    public function forbidding(RuleTarget $target, ?string $area, ?CarbonInterface $at = null): ?RuleInEffect
    {
        foreach ($this->rules->layered(NeverInitiateKind::NAME, $target, $at) as $rule) {
            $ruleArea = $rule->params['area'] ?? null;
            if ($ruleArea === null || $ruleArea === $area) {
                return $rule->params['forbids'] === true ? $rule : null;
            }
        }

        return null;
    }
}
