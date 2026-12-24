<?php

namespace App\Domain\Rules\Kinds;

use App\Domain\Actions\Rejection;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RulesServiceProvider;
use App\Domain\Rules\Scopes\ScopeType;
use App\Support\Registry\Named;

/**
 * Druh dohody (`rule_versions.kind`, ADR 0044): modul v podsložce `Kinds/<Druh>` registrovaný pod
 * {@see RulesServiceProvider::KINDS}. Jádro (zápis, nahrazení, výběr platné dohody) se podle
 * druhu nevětví: jestli ho vynucuje kód, na jakém rozsahu smí platit, jaké má parametry a co
 * platí bez dohody, říká modul. Nový druh = nový modul a registrace.
 */
interface RuleKind extends Named
{
    /**
     * Vynucuje druh kód (ADR 0044: nikdy nezahajuj, samostatnost, okno zpráv, čas porad, odpovědi zákazníkům)? Jen
     * vynucené druhy drží `EXCLUDE`: na stejném rozsahu a v témže tématu (`params.topic`, je-li) platí nejvýš jedna verze.
     */
    public function enforced(): bool;

    /**
     * Typy rozsahu ({@see ScopeType}), na kterých dohoda tohoto druhu smí platit.
     *
     * @return list<string>
     */
    public function scopeTypes(): array;

    /**
     * Ověří parametry druhu a vrátí je v uloženém tvaru.
     *
     * @param  array<mixed>  $params
     * @return array<string, mixed>
     *
     * @throws Rejection `invalid_rule_params`
     */
    public function params(array $params): array;

    /** Věta, která platí, když žádná dohoda tohoto druhu není (`null` = nic neplatí). */
    public function fallback(): ?string;

    /**
     * Platí pro cíl všechny dohody druhu, které ho pokrývají (volné věty: každá je jiná věc), a ne
     * jen ta nejkonkrétnější ({@see RulesInEffect::all()})? Co si mezi nimi odporuje, posoudí model.
     */
    public function stacks(): bool;

    /**
     * Co dohoda tohoto druhu je, jednou větou pro model, který větu řemeslníka zařazuje do katalogu
     * (#261). TODO(#746): změna textu pro model bez evalu.
     */
    public function guide(): string;
}
