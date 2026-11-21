<?php

namespace App\Domain\Rules\Scopes;

use App\Domain\Actions\Rejection;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\RulesServiceProvider;
use App\Domain\Rules\RuleTarget;
use App\Support\Registry\Named;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Typ rozsahu dohody (CONTEXT: Rozsah): firma, role, skupina, člověk, zakázka. Modul v podsložce
 * `Scopes/<Typ>` registrovaný pod {@see RulesServiceProvider::SCOPES}. Když se dvě dohody
 * střetnou, platí ta konkrétnější: zakázka > člověk > skupina > role > firma (ADR 0044, #259).
 */
interface ScopeType extends Named
{
    /** Jak konkrétní rozsah je: vyšší vyhrává (firma nejnižší, zakázka nejvyšší). */
    public function specificity(): int;

    /**
     * Uložené `scope_id` ze vstupu akce ve firmě z kontextu.
     *
     * @throws ModelNotFoundException člověk nebo zakázka jiné firmy (404)
     * @throws Rejection `invalid_rule_scope`
     */
    public function scopeId(?string $scopeId, string $companyId): string;

    /** Platí rozsah s tímto `scope_id` pro koho se ptáme? */
    public function covers(string $scopeId, RuleTarget $target): bool;

    /**
     * Pro koho rozsah s uloženým `scope_id` platí, v 1. pádě pro řemeslníka na kartě dohody (#261):
     * jméno z databáze, nikdy od modelu. Ve firmě z kontextu.
     *
     * @throws ModelNotFoundException
     */
    public function label(string $scopeId): string;

    /**
     * Zákazník, kterého se dohoda na rozsahu týká (člověk, zákazník zakázky), nebo `null`, když
     * se netýká jednoho zákazníka ({@see AgreeRule::customerId()}). Ve firmě z kontextu.
     *
     * @throws ModelNotFoundException
     */
    public function customerId(?string $scopeId): ?string;
}
