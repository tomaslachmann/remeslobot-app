<?php

namespace App\Domain\Rules\Scopes\Person;

use App\Domain\Actions\AggregateLookup;
use App\Domain\People\Person;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\Scopes\ScopeType;

/** Jeden člověk firmy. `scope_id` je ID člověka; člověk jiné firmy je 404. */
final readonly class PersonScopeType implements ScopeType
{
    public const string NAME = 'person';

    public function name(): string
    {
        return self::NAME;
    }

    public function specificity(): int
    {
        return 3;
    }

    public function scopeId(?string $scopeId, string $companyId): string
    {
        return AggregateLookup::find(Person::class, (string) $scopeId)->id;
    }

    public function covers(string $scopeId, RuleTarget $target): bool
    {
        return $target->personId === $scopeId;
    }

    /** Jméno, jak ho Bára ukazuje (s identifikátorem, ať se stejná jména rozeznají). */
    public function label(string $scopeId): string
    {
        return Person::query()->with('identifiers')->findOrFail($scopeId)->shownName() ?? 'člověk bez jména a kontaktu';
    }

    public function customerId(?string $scopeId): ?string
    {
        return $scopeId === null ? null : AggregateLookup::find(Person::class, $scopeId)->id;
    }
}
