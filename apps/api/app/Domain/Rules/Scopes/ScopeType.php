<?php

namespace App\Domain\Rules\Scopes;

use App\Domain\Actions\Rejection;
use App\Domain\Rules\RulesServiceProvider;
use App\Domain\Rules\RuleTargets;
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

    /**
     * Co modul ví o entitách s ID `$ids`, hromadně: širší rozsahy, do kterých každá patří, a jestli pro ni jde získat
     * povolení. Entita, která ve firmě z kontextu není, ve výsledku chybí: pak pro ni platí jen dohody celé firmy
     * a povolení nedostane ({@see RuleTargets}). Vztah říká jen užší o širším (zakázka ví, komu patří), nikdy obráceně.
     *
     * @param  list<string>  $ids  malými písmeny, bez opakování
     * @return array<string, Resolved> podle ID
     */
    public function resolve(array $ids): array;

    /**
     * Pro koho rozsah s uloženým `scope_id` platí, v 1. pádě pro řemeslníka na kartě dohody (#261):
     * jméno z databáze, nikdy od modelu. Ve firmě z kontextu.
     *
     * @throws ModelNotFoundException
     */
    public function label(string $scopeId): string;

    /**
     * Ví kód, koho rozsah pokrývá? Rozsah, jehož členy kód zatím nepočítá, Bára řemeslníkovi
     * nenabízí (`propose_rule`, review #1265): dohoda by se uložila, ale nikoho by nepokryla.
     */
    public function countsMembers(): bool;

    /** Druh záznamu, jehož adresu (`druh/uuid`) Bára u rozsahu pošle místo ID; `null`, když `scope_id` záznam není. */
    public function recordKind(): ?string;

    /** Co rozsah je a jaké `scope_id` čeká, jednou větou pro model (#261). TODO(#746): změna textu pro model bez evalu. */
    public function guide(): string;
}
