<?php

namespace App\Domain\Rules\Scopes\Company;

use App\Domain\Actions\Rejection;
use App\Domain\Actions\Targets\EntityRef;
use App\Domain\Rules\Scopes\CompanyWide;
use App\Domain\Rules\Scopes\Resolved;
use App\Domain\Rules\Scopes\ScopeType;
use App\Support\Tenancy\CompanyContext;

/** Celá firma: nejméně konkrétní rozsah, platí pro každého. `scope_id` je ID firmy. */
final readonly class CompanyScopeType implements CompanyWide, ScopeType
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

    public function resolve(array $ids): array
    {
        return array_fill_keys(array_filter($ids, fn (string $id): bool => $id === CompanyContext::active()), new Resolved([], true));
    }

    public function everything(): EntityRef
    {
        return new EntityRef(self::NAME, CompanyContext::active());
    }

    public function label(string $scopeId): string
    {
        return 'celá firma';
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
