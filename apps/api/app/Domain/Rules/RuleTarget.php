<?php

namespace App\Domain\Rules;

use App\Domain\Actions\Targets\EntityRef;
use App\Domain\Actions\Targets\Target;
use App\Domain\Rules\Scopes\ScopeType;

/**
 * Cíl, pro který se ptáme, která dohoda platí ({@see RulesInEffect}): entita a všechny rozsahy, do kterých patří.
 * Skládá ho jedno místo ({@see RuleTargets}) z toho, co o entitě řekne modul jejího typu ({@see ScopeType::resolve()}).
 */
final readonly class RuleTarget
{
    /** @param  list<EntityRef>  $scopes */
    public function __construct(
        public Target $target,
        /** Entita sama a širší rozsahy, do kterých patří, až po celou firmu. */
        public array $scopes,
        /** Jde pro cíl získat povolení nebo ztišení z dohody? Zákazy a „zeptej se“ platí vždy. */
        public bool $grantable,
        /** Cíl je jen možný: úkon se ho týkat může, ale neví se to (ADR 0051, invariant 2). Smí rozhodnutí jen zpřísnit. */
        public bool $possible,
    ) {}

    /** Možný cíl ({@see self::$possible}) uvnitř tohohle: entita `$narrower`, které se úkon týkat může (zakázka zákazníka). */
    public function narrowedTo(EntityRef $narrower): self
    {
        return new self(new Target($narrower, $this->target->relation), [$narrower, ...$this->scopes], $this->grantable, true);
    }

    /** Patří cíl do rozsahu dohody? */
    public function covers(string $scopeType, string $scopeId): bool
    {
        return array_any($this->scopes, fn (EntityRef $scope): bool => $scope->type === $scopeType && $scope->id === $scopeId);
    }

    /**
     * Rozsahy cíle jednoho typu, od entity k širším.
     *
     * @return list<string>
     */
    public function scopesOf(string $type): array
    {
        return array_values(array_map(fn (EntityRef $scope): string => $scope->id, array_filter($this->scopes, fn (EntityRef $scope): bool => $scope->type === $type)));
    }
}
