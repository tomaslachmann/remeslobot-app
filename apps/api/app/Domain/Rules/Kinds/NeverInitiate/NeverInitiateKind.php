<?php

namespace App\Domain\Rules\Kinds\NeverInitiate;

use App\Domain\Actions\Rejection;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;
use App\Domain\Rules\Scopes\Group\GroupScopeType;
use App\Domain\Rules\Scopes\Job\JobScopeType;
use App\Domain\Rules\Scopes\Person\PersonScopeType;
use App\Domain\Rules\Scopes\Role\RoleScopeType;

/**
 * Nikdy nezahajuj zprávu (ADR 0044, druh vynucený kódem). Parametr `forbids`: `true` = parťák
 * na rozsahu zprávu sám nezahájí, `false` = konkrétnější dohoda zákaz zruší („Novákovi piš“
 * proti firemnímu „nikdy nezahajuj“, #259); platí ta konkrétnější ({@see RulesInEffect}).
 * Bez dohody nic nezakazuje.
 *
 * TODO(#260): oblast (`appointments`, `money`, `messages`) jako volitelný parametr a vynucení
 * v bráně nástrojů a `CustomerOutbox` (`agreement_forbids`).
 */
final readonly class NeverInitiateKind implements RuleKind
{
    public const string NAME = 'never_initiate';

    public function name(): string
    {
        return self::NAME;
    }

    public function enforced(): bool
    {
        return true;
    }

    public function scopeTypes(): array
    {
        return [CompanyScopeType::NAME, RoleScopeType::NAME, GroupScopeType::NAME, PersonScopeType::NAME, JobScopeType::NAME];
    }

    public function params(array $params): array
    {
        if (array_keys($params) !== ['forbids'] || ! is_bool($params['forbids'])) {
            throw new Rejection('invalid_rule_params', 'Dohoda „nikdy nezahajuj“ potřebuje jen `forbids` (ano/ne).');
        }

        return ['forbids' => $params['forbids']];
    }

    public function fallback(): ?string
    {
        return null;
    }

    /** Na rozsahu platí jen jedna: konkrétnější dohoda firemní zákaz zruší („Novákovi piš“). */
    public function stacks(): bool
    {
        return false;
    }

    /** TODO(#260): text zatím nikdo nečte, do modelu půjde s katalogem vynucených druhů v `propose_rule`. */
    public function guide(): string
    {
        return 'Zákaz, abys na rozsahu sama zahajovala zprávy zákazníkům (forbids true), nebo jeho zrušení pro konkrétnější rozsah (forbids false).';
    }
}
