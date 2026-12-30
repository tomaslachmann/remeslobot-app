<?php

namespace App\Domain\Rules;

use App\Domain\Actions\Targets\Certainty;
use App\Domain\Actions\Targets\EntityRef;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Rules\Scopes\CompanyWide;
use App\Domain\Rules\Scopes\MayBeConcerned;
use App\Domain\Rules\Scopes\Resolved;
use App\Domain\Rules\Scopes\ScopeType;
use App\Domain\Rules\Scopes\ScopeTypes;
use App\Support\Memo\ScopedMemo;
use App\Support\Tenancy\CompanyContext;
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
        return $entity === null ? $this->company() : $this->ofAll([$entity])[0];
    }

    /**
     * Cíle entit `$entities` pro toho, kdo dohody čte, vyřešené najednou.
     *
     * @param  list<EntityRef>  $entities
     * @return list<RuleTarget>
     */
    public function ofAll(array $entities): array
    {
        return $this->resolve(array_map(fn (EntityRef $entity): Target => new Target($entity, Relation::Subject), $entities));
    }

    /**
     * Cíle entit `$targets`. Moduly typů se ptá hromadně a po vrstvách (entity, pak rozsahy, do kterých patří), každé
     * entity jen jednou: dotazů je tolik, kolik je typů a vrstev, ne kolik je entit.
     *
     * @param  list<Target>  $targets
     * @return list<RuleTarget>
     */
    private function resolve(array $targets): array
    {
        /** @var array<string, array<string, Resolved|null>> $known podle typu a ID; `null` je entita, kterou modul nenašel */
        $known = [];
        $pending = array_map(fn (Target $target): EntityRef => $target->entity, $targets);
        while ($pending !== []) {
            $asked = [];
            foreach ($pending as $entity) {
                if (! array_key_exists($entity->id, $known[$entity->type] ?? [])) {
                    $asked[$entity->type][$entity->id] = true;
                }
            }
            $pending = [];
            foreach ($asked as $type => $ids) {
                $found = $this->found($type, array_map(strval(...), array_keys($ids)));
                foreach (array_keys($ids) as $id) {
                    $known[$type][$id] = $found[$id] ?? null;
                    $pending = [...$pending, ...($found[$id]->within ?? [])];
                }
            }
        }
        $everything = $this->everything();

        return array_map(function (Target $target) use ($known, $everything): RuleTarget {
            $scopes = [];
            $grantable = true;
            $walk = [$target->entity];
            while ($walk !== []) {
                $entity = array_shift($walk);
                if (array_any($scopes, $entity->is(...))) {
                    continue;
                }
                $resolved = $known[$entity->type][$entity->id] ?? null;
                $grantable = $grantable && $resolved?->grantable === true;
                if ($resolved !== null) {
                    $scopes[] = $entity;
                    $walk = [...$walk, ...$resolved->within];
                }
            }

            return new RuleTarget($target, array_any($scopes, $everything->is(...)) ? $scopes : [...$scopes, $everything], $grantable, false);
        }, $targets);
    }

    /**
     * Co o entitách řekne modul jejich typu; ve výpisu karet jednou pro všechny karty téže entity ({@see ScopedMemo}).
     *
     * @param  non-empty-list<string>  $ids
     * @return array<string, Resolved>
     */
    private function found(string $type, array $ids): array
    {
        return ScopedMemo::rememberEach(self::class.':'.CompanyContext::current().":{$type}", $ids, fn (array $missing): array => $this->scopes->find($type)?->resolve($missing) ?? []);
    }

    /**
     * Cíle úkonu s deklarovanými entitami `$declared`, pro které se rozhoduje. Úkon bez entity se týká jen firmy.
     *
     * - Entita, která patří do rozsahů jiné entity úkonu (zákazník a jeho zakázka), vlastní cíl nemá: o ní rozhoduje cíl
     *   té užší, kde je konkrétnější dohoda vidět. Entita, u které se neví, čeho užšího se úkon týká, ho má i vedle té užší:
     *   ta je jen navržená, takže smí zpřísnit, ale dohody člověka nepřebije.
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
        $resolved = $this->resolve($declared);
        $targets = array_values(array_filter($resolved, fn (RuleTarget $target): bool => $target->target->certainty === Certainty::Within || ! array_any(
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
                    $possible[] = $target->narrowedTo(new EntityRef($type->name(), $id));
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
