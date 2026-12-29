<?php

namespace App\Domain\Rules\Scopes\Group;

use App\Domain\Actions\Rejection;
use App\Domain\People\Groups\PersonGroup;
use App\Domain\People\Groups\PersonGroups;
use App\Domain\Rules\Scopes\Resolved;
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

    public function resolve(array $ids): array
    {
        return array_fill_keys(array_filter($ids, fn (string $id): bool => PersonGroup::tryFrom($id) !== null), new Resolved([], true));
    }

    /** Skupina lidí, česky pro řemeslníka (jen popisek). */
    public function label(string $scopeId): string
    {
        return match (PersonGroup::from($scopeId)) {
            PersonGroup::Regular => 'stálí zákazníci',
            PersonGroup::New => 'noví zákazníci',
        };
    }

    /** Kdo do skupiny patří, počítá kód ({@see PersonGroups}) a člověk je do svých skupin řadí sám ({@see ScopeType::resolve()}). */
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
        return 'skupina lidí, scope_id je jedna z: '.implode(', ', array_column(PersonGroup::cases(), 'value')).'.';
    }
}
