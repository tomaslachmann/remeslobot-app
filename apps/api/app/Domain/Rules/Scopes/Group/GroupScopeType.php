<?php

namespace App\Domain\Rules\Scopes\Group;

use App\Domain\Actions\Rejection;
use App\Domain\People\Groups\PersonGroup;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\Scopes\ScopeType;

/** Skupina lidí (CONTEXT: Skupina), třeba stálí zákazníci. `scope_id` je hodnota skupiny. */
final readonly class GroupScopeType implements ScopeType
{
    public const string NAME = 'group';

    public function name(): string
    {
        return self::NAME;
    }

    public function specificity(): int
    {
        return 2;
    }

    public function scopeId(?string $scopeId, string $companyId): string
    {
        return (PersonGroup::tryFrom((string) $scopeId) ?? throw new Rejection('invalid_rule_scope', 'Takovou skupinu neznám.'))->value;
    }

    public function covers(string $scopeId, RuleTarget $target): bool
    {
        return in_array(PersonGroup::from($scopeId), $target->groups, true);
    }

    /** Skupina lidí, česky pro řemeslníka (jen popisek). */
    public function label(string $scopeId): string
    {
        return match (PersonGroup::from($scopeId)) {
            PersonGroup::Regular => 'stálí zákazníci',
            PersonGroup::New => 'noví zákazníci',
        };
    }

    public function customerId(?string $scopeId): null
    {
        return null;
    }
}
