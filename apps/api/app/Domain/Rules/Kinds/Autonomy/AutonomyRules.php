<?php

namespace App\Domain\Rules\Kinds\Autonomy;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rules\Kinds\NeverInitiate\MessageAreas;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTarget;
use App\Support\Tenancy\CompanyContext;

/**
 * Povolení oblastí z dohod o samostatnosti ({@see AutonomyKind}, #1446): brána ({@see AreaPermissions}), složka
 * myšlení i Šuplík čtou totéž. Úroveň pro oblast dá nejkonkrétnější dohoda, která se na oblast vztahuje
 * ({@see RulesInEffect::onTopic()}); bez dohody se parťák zeptá.
 *
 * Brána: oblast typu akce je z registru ({@see ActionAreas}), typ bez oblasti povolení nedostane (rozhodne o něm třída
 * rizika jako bez povolení). Bez zákazníka platí jen dohody firmy. Zákazník „mluvím jen já“ povolení nedostane
 * (rozhodl orchestrátor 5. 12. 2026). Kdykoli se nedá přečíst, komu akce patří (aktér bez firmy, zákazník, který ve
 * firmě není), povolení se nedá. Změna ceníku a mazání oblast nemají, takže je povolení nepustí.
 * TODO(#194): parťák za uživatele (`Actor::assistantFor`) nesmí dostat víc, než smí uživatel sám.
 */
final readonly class AutonomyRules implements AreaPermissions
{
    public function __construct(private RulesInEffect $rules, private ActionAreas $types, private MessageAreas $areas) {}

    public function granted(Actor $actor, string $type, ?string $personId): bool
    {
        $area = $this->types->of($type);
        if ($area === null || $actor->companyId === null) {
            return false;
        }

        return CompanyContext::run($actor->companyId, function () use ($area, $personId): bool {
            $target = $personId === null ? new RuleTarget : $this->customer($personId);

            return $target !== null && AutonomyKind::grants($this->level($target, $area->name()));
        });
    }

    /**
     * Oblasti, o kterých pro cíl `$target` platí dohoda, s její úrovní; oblast bez dohody chybí (parťák se zeptá).
     * Ve firmě z `CompanyContext::run()` volajícího.
     *
     * @return list<array{area: string, level: string}>
     */
    public function overview(RuleTarget $target): array
    {
        $layers = $this->rules->layered(AutonomyKind::NAME, $target);
        $overview = [];
        foreach ($this->areas->names() as $area) {
            $rule = RulesInEffect::onTopic($layers, $area);
            if ($rule !== null) {
                $overview[] = ['area' => $area, 'level' => AutonomyKind::levelOf($rule->params)];
            }
        }

        return $overview;
    }

    /** Úroveň pro oblast `$area` a cíl `$target`; bez dohody „zeptá se“. */
    private function level(RuleTarget $target, string $area): string
    {
        $rule = RulesInEffect::onTopic($this->rules->layered(AutonomyKind::NAME, $target), $area);

        return $rule === null ? AutonomyKind::ASK : AutonomyKind::levelOf($rule->params);
    }

    /** Cíl zákazníka (i sloučeného do jiného), nebo `null`, když ve firmě není nebo je „mluvím jen já“. */
    private function customer(string $personId): ?RuleTarget
    {
        $person = Person::query()->with('roles')->find(PersonMerge::currentId($personId));

        return $person === null || RoomCustomer::silentPerson($person) ? null : RuleTarget::forCustomer($person);
    }
}
