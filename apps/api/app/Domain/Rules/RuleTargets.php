<?php

namespace App\Domain\Rules;

use App\Domain\Actions\Targets\Certainty;
use App\Domain\Actions\Targets\EntityRef;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Rules\Scopes\CompanyWide;
use App\Domain\Rules\Scopes\MayBeConcerned;
use App\Domain\Rules\Scopes\ScopeType;
use App\Domain\Rules\Scopes\ScopeTypes;
use LogicException;

/**
 * Jediné místo, kde se z entity stane cíl dohod ({@see RuleTarget}): rozsahy, do kterých patří, řeknou moduly typů
 * ({@see ScopeType::resolve()}) a tady se jen složí. Čte ve firmě z `CompanyContext::run()` volajícího (RLS).
 *
 * Entita, kterou její modul ve firmě nenajde, cílem zůstává: platí pro ni dohody celé firmy, povolení ani ztišení
 * ale nedostane. Stejně tak cíl, kterému povolení nedovolí kterýkoli z jeho rozsahů.
 */
final readonly class RuleTargets
{
    public function __construct(private ScopeTypes $scopes) {}

    /** Cíl bez entity: platí pro něj jen dohody celé firmy. */
    public function company(): RuleTarget
    {
        $everything = $this->everything();

        return new RuleTarget(new Target($everything, Relation::Subject), [$everything], true, false);
    }

    /** Cíl entity pro toho, kdo dohody čte (složka, Šuplík); bez entity jen firma. */
    public function of(?EntityRef $entity): RuleTarget
    {
        return $entity === null ? $this->company() : $this->resolve(new Target($entity, Relation::Subject));
    }

    public function resolve(Target $target): RuleTarget
    {
        $scopes = [];
        $grantable = true;
        $pending = [$target->entity];
        while ($pending !== []) {
            $entity = array_shift($pending);
            if (array_any($scopes, $entity->is(...))) {
                continue;
            }
            $resolved = $this->scopes->find($entity->type)?->resolve($entity->id);
            $grantable = $grantable && $resolved?->grantable === true;
            if ($resolved !== null) {
                $scopes[] = $entity;
                $pending = [...$pending, ...$resolved->within];
            }
        }
        $everything = $this->everything();

        return new RuleTarget($target, array_any($scopes, $everything->is(...)) ? $scopes : [...$scopes, $everything], $grantable, false);
    }

    /**
     * Cíle úkonu s deklarovanými entitami `$declared`, pro které se rozhoduje. Úkon bez entity se týká jen firmy.
     *
     * - Entita, která patří do rozsahů jiné entity úkonu (zákazník a jeho zakázka), vlastní cíl nemá: o ní rozhoduje cíl
     *   té užší, kde je konkrétnější dohoda vidět.
     * - Cíl, u kterého se neví, čeho užšího uvnitř se úkon týká ({@see Certainty::Within}), přidá možné cíle: rozsahy,
     *   na kterých platí některá z dohod `$scopesWithAgreement` a které se ho podle svého modulu mohou týkat
     *   ({@see MayBeConcerned}). Dotazů je tolik, kolik je deklarovaných entit a typů, ne kolik je možných cílů.
     *
     * @param  list<Target>  $declared
     * @param  list<EntityRef>  $scopesWithAgreement
     * @return non-empty-list<RuleTarget>
     */
    public function ofAct(array $declared, array $scopesWithAgreement): array
    {
        $resolved = array_map($this->resolve(...), $declared);
        $targets = array_values(array_filter($resolved, fn (RuleTarget $target): bool => ! array_any(
            $resolved,
            fn (RuleTarget $other): bool => $other !== $target && ! $other->target->entity->is($target->target->entity) && $other->covers($target->target->entity->type, $target->target->entity->id),
        )));
        if ($targets === []) {
            return [$this->company()];
        }
        $possible = [];
        foreach ($targets as $target) {
            foreach ($target->target->certainty === Certainty::Within ? $this->scopes->all() : [] as $type) {
                $ids = array_values(array_map(fn (EntityRef $scope): string => $scope->id, array_filter($scopesWithAgreement, fn (EntityRef $scope): bool => $scope->type === $type->name())));
                foreach ($type instanceof MayBeConcerned && $ids !== [] ? $type->concerning($ids, $target) : [] as $id) {
                    $possible[] = $target->narrowedTo(new EntityRef($type->name(), $id), possible: true);
                }
            }
        }

        return [...$targets, ...$possible];
    }

    private function everything(): EntityRef
    {
        $type = array_find($this->scopes->all(), fn (ScopeType $type): bool => $type instanceof CompanyWide);

        return $type instanceof CompanyWide ? $type->everything() : throw new LogicException('Žádný typ rozsahu neplatí pro celou firmu.');
    }
}
