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
use App\Domain\Rules\RuleInEffect;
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
     * Všechny oblasti v pořadí registru s úrovní pro cíl `$target` a s tím, jestli dnes něco povolí (`allows`: úroveň
     * jednat sama v oblasti, kterou deklaruje aspoň jeden typ úkonu); oblast bez dohody má úroveň „zeptá se“. Pro
     * zákazníka „mluvím jen já“ nebo mimo firmu nic, jako u brány. Ve firmě z `CompanyContext::run()` volajícího.
     *
     * @return list<array{area: string, level: string, allows: bool}>
     */
    public function overview(RuleTarget $target): array
    {
        return self::withoutVersions($this->overviewWithVersions($target));
    }

    /**
     * @param  list<array{area: string, level: string, allows: bool, version_id: ?string}>  $items
     * @return list<array{area: string, level: string, allows: bool}>
     */
    public static function withoutVersions(array $items): array
    {
        return array_map(fn (array $item): array => ['area' => $item['area'], 'level' => $item['level'], 'allows' => $item['allows']], $items);
    }

    /**
     * Totéž co {@see overview()}, ke každé oblasti i ID verze dohody, ze které úroveň je: přihrádka Dohody podle toho
     * pozná, které dohody přehled skutečně ukazuje, a v pravidlech je neopakuje. Oblast bez dohody je v přehledu
     * také, s úrovní „zeptá se“ a bez ID (rozhodl zakladatel 9. 12. 2026). Dohoda, kterou přehled nepoužil
     * (třeba oblast, kterou server nezná), mezi ID není.
     *
     * @return list<array{area: string, level: string, allows: bool, version_id: ?string}>
     */
    public function overviewWithVersions(RuleTarget $target): array
    {
        if ($target->personId !== null && $this->customer($target->personId) === null) {
            return [];
        }
        $layers = $this->rules->layered(AutonomyKind::NAME, $target);
        $declared = $this->types->declared();
        $overview = [];
        foreach ($this->areas->names() as $area) {
            $rule = AreaAgreements::onTopic($layers, $area);
            $level = self::levelFrom($rule);
            $overview[] = ['area' => $area, 'level' => $level, 'allows' => AutonomyKind::grants($level) && in_array($area, $declared, true), 'version_id' => $rule?->versionId];
        }

        return $overview;
    }

    /** Úroveň pro oblast `$area` a cíl `$target`; bez dohody „zeptá se“. */
    private function level(RuleTarget $target, string $area): string
    {
        return self::levelFrom(AreaAgreements::onTopic($this->rules->layered(AutonomyKind::NAME, $target), $area));
    }

    /** Jediná definice výchozí úrovně: bez dohody se parťák zeptá. */
    private static function levelFrom(?RuleInEffect $rule): string
    {
        return $rule === null ? AutonomyKind::ASK : AutonomyKind::levelOf($rule->params);
    }

    /** Cíl zákazníka (i sloučeného do jiného), nebo `null`, když ve firmě není nebo je „mluvím jen já“. */
    private function customer(string $personId): ?RuleTarget
    {
        $person = Person::query()->with('roles')->find(PersonMerge::currentId($personId));

        return $person === null || RoomCustomer::silentPerson($person) ? null : RuleTarget::forCustomer($person);
    }
}
