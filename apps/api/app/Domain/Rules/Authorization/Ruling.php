<?php

namespace App\Domain\Rules\Authorization;

use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTarget;

/**
 * Jedno rozhodování ({@see Authorization::decide()}): úkon, jeho cíle a platné dohody firmy načtené jednou. Soudci
 * ({@see Judge}) z něj jen čtou, takže počet dotazů neroste s počtem druhů ani cílů.
 */
final readonly class Ruling
{
    /**
     * @param  non-empty-list<RuleTarget>  $targets
     * @param  list<RuleInEffect>  $rules  všechny platné dohody firmy od nejkonkrétnější ({@see RulesInEffect::ranked()})
     */
    public function __construct(
        public Act $act,
        /** Cíle úkonu a za nimi možné cíle ({@see RuleTarget::$possible}). */
        public array $targets,
        private array $rules,
    ) {}

    /**
     * Dohody druhu `$kind`, do jejichž rozsahu cíl patří, od nejkonkrétnější a na stejné úrovni od novější.
     *
     * @return list<RuleInEffect>
     */
    public function rules(string $kind, RuleTarget $target): array
    {
        return array_values(array_filter(
            $this->rules,
            fn (RuleInEffect $rule): bool => $rule->kind === $kind && $rule->scopeType !== null && $rule->scopeId !== null && $target->covers($rule->scopeType, $rule->scopeId),
        ));
    }
}
