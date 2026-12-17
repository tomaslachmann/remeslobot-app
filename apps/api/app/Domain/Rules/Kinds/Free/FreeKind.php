<?php

namespace App\Domain\Rules\Kinds\Free;

use App\Domain\Actions\Rejection;
use App\Domain\Rules\Kinds\SelfDisables;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;
use App\Domain\Rules\Scopes\Group\GroupScopeType;
use App\Domain\Rules\Scopes\Job\JobScopeType;
use App\Domain\Rules\Scopes\Person\PersonScopeType;
use App\Domain\Rules\Scopes\Role\RoleScopeType;

/**
 * Volná dohoda (ADR 0044, #261): věta řemeslníka, kterou nejde zařadit mezi vynucené druhy
 * („nabídky urguj po pěti dnech“). Kód ji nevynucuje a nečte (ADR 0041). Uloží se s rozsahem
 * a kanonickou větou a jde do složky jako věta, kterou se Bára řídí. Platí na každém rozsahu.
 * Všechny volné dohody, které cíl pokrývají, platí najednou ({@see RulesInEffect::all()}): každá
 * je o něčem jiném. Co si odporuje, posoudí model: ve složce každá nese, od kdy platí, a u rozporu
 * platí novější. Novou větu, která starou na stejném rozsahu mění, navrhne Bára jako její nahrazení
 * (`supersedes` v `propose_rule`, #261); ukončení bez náhrady přinese vypínač v Šuplíku (#295).
 * Bez dohody neplatí nic. Jako jediný druh se sama vypne po třech zahozených krocích ({@see SelfDisables}, #1219).
 */
final readonly class FreeKind implements SelfDisables
{
    public const string NAME = 'free';

    public function name(): string
    {
        return self::NAME;
    }

    public function enforced(): bool
    {
        return false;
    }

    public function scopeTypes(): array
    {
        return [CompanyScopeType::NAME, RoleScopeType::NAME, GroupScopeType::NAME, PersonScopeType::NAME, JobScopeType::NAME];
    }

    public function params(array $params): array
    {
        if ($params !== []) {
            throw new Rejection('invalid_rule_params', 'Volná dohoda je jen věta, parametry nemá.');
        }

        return [];
    }

    public function fallback(): ?string
    {
        return null;
    }

    public function stacks(): bool
    {
        return true;
    }

    public function guide(): string
    {
        return 'Cokoli jiného, čím se máš řídit: jak a kdy urgovat, co firma dělá a nedělá, jak s kým jednat. Pohlídáš to sama podle věty.';
    }
}
