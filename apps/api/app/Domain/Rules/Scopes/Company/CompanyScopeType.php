<?php

namespace App\Domain\Rules\Scopes\Company;

use App\Domain\Actions\Rejection;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\Scopes\ScopeType;

/** Celá firma: nejméně konkrétní rozsah, platí pro každého. `scope_id` je ID firmy. */
final readonly class CompanyScopeType implements ScopeType
{
    public const string NAME = 'company';

    public function name(): string
    {
        return self::NAME;
    }

    public function specificity(): int
    {
        return 0;
    }

    public function scopeId(?string $scopeId, string $companyId): string
    {
        if ($scopeId !== null && strtolower($scopeId) !== $companyId) {
            throw new Rejection('invalid_rule_scope', 'Dohoda pro firmu platí jen pro tvoji firmu.');
        }

        return $companyId;
    }

    public function covers(string $scopeId, RuleTarget $target): bool
    {
        return true;
    }

    public function label(string $scopeId): string
    {
        return 'celá firma';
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
        return 'celá firma, scope_id vynech.';
    }
}
