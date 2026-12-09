<?php

namespace App\Domain\Rules\Kinds\Autonomy;

use App\Domain\Actions\Actor;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTarget;
use App\Support\Tenancy\CompanyContext;

/**
 * Povolení oblastí z dohod o samostatnosti ({@see AutonomyKind}, #1446): brána ({@see AreaPermissions}), složka
 * myšlení i Šuplík čtou totéž. Úroveň pro oblast dá nejkonkrétnější dohoda, která se na oblast vztahuje
 * ({@see AreaAgreements::onTopic()}); bez dohody se parťák zeptá.
 *
 * Brána: oblast typu akce je z registru ({@see ActionAreas}), typ bez oblasti povolení nedostane (rozhodne o něm třída
 * rizika jako bez povolení). Bez zákazníka platí jen dohody firmy. Zákazník „mluvím jen já“ povolení nedostane
 * (rozhodl orchestrátor 5. 12. 2026). Kdykoli se nedá přečíst, komu akce patří (aktér bez firmy, zákazník, který ve
 * firmě není), povolení se nedá. Změna ceníku a mazání oblast nemají, takže je povolení nepustí.
 * Akce s podpisem ({@see RequiresSignature}) povolení nedostane: dohoda vzniká kartou bez podpisu a zakladatel
 * rozhodl, že podpis nahradí jen podepsané povolení oblasti (5. 11. 2026, #275; review #1804 S2).
 * TODO(#58): podepsaná dohoda samostatnosti, pak `GrantReplacesSignature` povolit.
 * TODO(#194): parťák za uživatele (`Actor::assistantFor`) nesmí dostat víc, než smí uživatel sám.
 */
final readonly class AutonomyRules implements AreaPermissions
{
    public function __construct(private RulesInEffect $rules, private ActionAreas $types, private MessageAreas $areas) {}

    public function granted(Actor $actor, string $type, ?string $personId): bool
    {
        $area = $this->types->of($type);
        if ($area === null || $actor->companyId === null || is_a($type, RequiresSignature::class, true)) {
            return false;
        }

        return CompanyContext::run($actor->companyId, function () use ($area, $personId): bool {
            $target = $personId === null ? new RuleTarget : $this->customer($personId);

            return $target !== null && AutonomyKind::grants($this->level($target, $area->name()));
        });
    }

    /**
     * Oblasti, o kterých pro cíl `$target` platí dohoda, s její úrovní a s tím, jestli dnes něco povolí (`allows`: úroveň
     * jednat sama v oblasti, kterou deklaruje aspoň jeden typ úkonu); oblast bez dohody chybí (parťák se zeptá). Pro
     * zákazníka „mluvím jen já“ nebo mimo firmu nic, jako u brány. Ve firmě z `CompanyContext::run()` volajícího.
     *
     * @return list<array{area: string, level: string, allows: bool}>
     */
    public function overview(RuleTarget $target): array
    {
        if ($target->personId !== null && $this->customer($target->personId) === null) {
            return [];
        }
        $layers = $this->rules->layered(AutonomyKind::NAME, $target);
        $declared = $this->types->declared();
        $overview = [];
        foreach ($this->areas->names() as $area) {
            $rule = AreaAgreements::onTopic($layers, $area);
            if ($rule !== null) {
                $level = AutonomyKind::levelOf($rule->params);
                $overview[] = ['area' => $area, 'level' => $level, 'allows' => AutonomyKind::grants($level) && in_array($area, $declared, true)];
            }
        }

        return $overview;
    }

    /**
     * ID verzí dohod o samostatnosti, ze kterých je {@see overview()} pro cíl `$target` složený: oddíl, který
     * přehled ukazuje, je nemá opakovat jako obyčejná pravidla. Ve firmě z `CompanyContext::run()` volajícího.
     *
     * @return list<string>
     */
    public function overviewVersionIds(RuleTarget $target): array
    {
        $ids = array_map(fn ($rule): ?string => $rule->versionId, $this->rules->layered(AutonomyKind::NAME, $target));

        return array_values(array_filter($ids, fn (?string $id): bool => $id !== null));
    }

    /** Úroveň pro oblast `$area` a cíl `$target`; bez dohody „zeptá se“. */
    private function level(RuleTarget $target, string $area): string
    {
        $rule = AreaAgreements::onTopic($this->rules->layered(AutonomyKind::NAME, $target), $area);

        return $rule === null ? AutonomyKind::ASK : AutonomyKind::levelOf($rule->params);
    }

    /** Cíl zákazníka (i sloučeného do jiného), nebo `null`, když ve firmě není nebo je „mluvím jen já“. */
    private function customer(string $personId): ?RuleTarget
    {
        $person = Person::query()->with('roles')->find(PersonMerge::currentId($personId));

        return $person === null || RoomCustomer::silentPerson($person) ? null : RuleTarget::forCustomer($person);
    }
}
