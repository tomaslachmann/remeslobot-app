<?php

namespace Tests\Support\Rules;

use App\Domain\Actions\Targets\EntityRef;
use App\Domain\People\Person;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\Scopes\MayBeConcerned;
use App\Domain\Rules\Scopes\Resolved;
use App\Domain\Rules\Scopes\ScopeType;
use LogicException;

/**
 * Druh entity, který aplikace nezná: stavba (místo, kde firma pracuje pro zákazníka). Test jím dokládá, že nový druh
 * entity je jen modul a registrace: dohoda na stavbě rozhodne o úkonu, aniž se změní úkon, rozhodování nebo soudci.
 */
final class SiteScopeType implements MayBeConcerned, ScopeType
{
    public const string NAME = 'site';

    /** @var array<string, array{owner: string, grantable: bool}> stavby a jejich zákazníci */
    public static array $sites = [];

    public function name(): string
    {
        return self::NAME;
    }

    public function specificity(): int
    {
        return 5;
    }

    public function scopeId(?string $scopeId, string $companyId): string
    {
        return (string) $scopeId;
    }

    public function resolve(array $ids): array
    {
        return array_map(fn (array $site): Resolved => new Resolved([Person::ref($site['owner'])], $site['grantable']), array_intersect_key(self::$sites, array_flip($ids)));
    }

    public function concerning(array $scopeIds, RuleTarget $target): array
    {
        return array_values(array_filter($scopeIds, fn (string $id): bool => in_array(self::$sites[$id]['owner'] ?? null, $target->scopesOf(Person::ENTITY), true)));
    }

    public function label(string $scopeId): string
    {
        return "stavba {$scopeId}";
    }

    public function countsMembers(): bool
    {
        return true;
    }

    public function recordKind(): ?string
    {
        return null;
    }

    public function guide(): string
    {
        throw new LogicException('Stavbu modelu nenabízíme.');
    }

    public static function ref(string $id): EntityRef
    {
        return new EntityRef(self::NAME, $id);
    }
}
