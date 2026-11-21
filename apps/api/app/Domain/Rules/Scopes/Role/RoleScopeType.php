<?php

namespace App\Domain\Rules\Scopes\Role;

use App\Domain\Actions\Rejection;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\Scopes\ScopeType;

/** Role člověka (CONTEXT: Role), třeba všichni zákazníci. `scope_id` je hodnota role. */
final readonly class RoleScopeType implements ScopeType
{
    public const string NAME = 'role';

    public function name(): string
    {
        return self::NAME;
    }

    public function specificity(): int
    {
        return 1;
    }

    public function scopeId(?string $scopeId, string $companyId): string
    {
        return (PersonRole::tryFrom((string) $scopeId) ?? throw new Rejection('invalid_rule_scope', 'Takovou roli neznám.'))->value;
    }

    public function covers(string $scopeId, RuleTarget $target): bool
    {
        return in_array(PersonRole::from($scopeId), $target->roles, true);
    }

    /** Lidé s rolí, česky pro řemeslníka (jen popisek, chování role nemají, #132). */
    public function label(string $scopeId): string
    {
        return match (PersonRole::from($scopeId)) {
            PersonRole::Customer => 'všichni zákazníci',
            PersonRole::Shop => 'obchody a dodavatelé',
            PersonRole::Colleague => 'kolegové',
            PersonRole::Accountant => 'účetní',
            PersonRole::Helper => 'pomocníci',
        };
    }

    public function customerId(?string $scopeId): null
    {
        return null;
    }

    public function countsMembers(): bool
    {
        return true;
    }

    public function recordKind(): null
    {
        return null;
    }

    public function guide(): string
    {
        return 'všichni lidé s rolí, scope_id je jedna z: '.implode(', ', array_column(PersonRole::cases(), 'value')).'.';
    }
}
