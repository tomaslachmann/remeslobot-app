<?php

namespace App\Domain\Rules\Scopes\Job;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Jobs\Job;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\Scopes\ScopeType;

/** Jedna zakázka: nejkonkrétnější rozsah. `scope_id` je ID zakázky; zakázka jiné firmy je 404. */
final readonly class JobScopeType implements ScopeType
{
    public const string NAME = 'job';

    public function name(): string
    {
        return self::NAME;
    }

    public function specificity(): int
    {
        return 4;
    }

    public function scopeId(?string $scopeId, string $companyId): string
    {
        return AggregateLookup::find(Job::class, (string) $scopeId)->id;
    }

    public function covers(string $scopeId, RuleTarget $target): bool
    {
        return $target->jobId === $scopeId;
    }
}
