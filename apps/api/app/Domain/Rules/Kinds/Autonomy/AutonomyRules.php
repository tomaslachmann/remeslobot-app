<?php

namespace App\Domain\Rules\Kinds\Autonomy;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\GrantReplacesSignature;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\AreaGrants;
use App\Domain\Rules\Internal\RuleLocks;
use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;
use App\Domain\Rules\Scopes\Person\PersonScopeType;
use App\Domain\Rules\Scopes\ScopeTypes;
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
 * Akci s podpisem ({@see RequiresSignature}) povolí jen dohoda, kterou řemeslník podepsal ({@see RuleInEffect::$signed},
 * #1617), a jen když podpis nahradit smí ({@see GrantReplacesSignature}; zakladatel 5. 11. 2026, #275; review #1804 S2).
 * Povolení z karty návrhu ({@see AreaGrants}, #488) zakládá dohody téhož druhu.
 * TODO(#194): parťák za uživatele (`Actor::assistantFor`) nesmí dostat víc, než smí uživatel sám.
 */
final readonly class AutonomyRules implements AreaGrants, AreaPermissions
{
    public function __construct(private RulesInEffect $rules, private ActionAreas $types, private MessageAreas $areas, private ScopeTypes $scopes) {}

    public function granted(Actor $actor, string $type, ?string $personId): bool
    {
        return AutonomyKind::grants($this->agreedLevel($actor, $type, $personId) ?? AutonomyKind::WITHOUT_AGREEMENT);
    }

    /**
     * Úroveň dohody, podle které parťák úkon typu `$type` pro zákazníka `$personId` dělá, nebo `null`, když se na oblast
     * typu žádná dohoda nevztahuje (parťák se zeptá) nebo se povolení dát nedá (viz třída). Má-li dohodu i oblast
     * `$topic` (téma vlastní zprávy, #2023), platí přísnější z obou (rozhodl orchestrátor 14. 12. 2026), u úzké oblasti
     * i z oblasti, do které patří (text s tématem připomínání nabídek drží i „zeptej se“ v penězích, #56); oblast tématu
     * bez dohody nic nemění. Brána čte jen, jestli úroveň povolí ({@see granted()}), vlastní text i to, jestli dát vědět.
     */
    public function agreedLevel(Actor $actor, string $type, ?string $personId, ?string $topic = null): ?string
    {
        $area = $this->types->of($type);
        if ($area === null || $actor->companyId === null) {
            return null;
        }
        $needsSignature = is_a($type, RequiresSignature::class, true);
        if ($needsSignature && ! is_a($type, GrantReplacesSignature::class, true)) {
            return null;
        }

        return CompanyContext::run($actor->companyId, function () use ($area, $personId, $topic, $needsSignature): ?string {
            $target = $personId === null ? new RuleTarget : $this->customer($personId);
            $layers = $target === null ? [] : $this->rules->layered(AutonomyKind::NAME, $target);
            $own = AreaAgreements::onTopic($layers, $area->name());
            if ($own === null || ($needsSignature && ! $own->signed)) {
                return null;
            }
            $level = AutonomyKind::levelOf($own->params);
            foreach ($topic === null ? [] : $this->areas->covering($topic) as $spoken) {
                $rule = AreaAgreements::onTopic($layers, $spoken);
                $level = self::stricter($level, $rule === null ? null : AutonomyKind::levelOf($rule->params));
            }

            return $level;
        });
    }

    /**
     * Všechny oblasti v pořadí registru s úrovní pro cíl `$target` a s tím, jestli dnes něco povolí (`allows`: úroveň
     * jednat sama v oblasti, kterou deklaruje aspoň jeden typ úkonu); oblast bez dohody má úroveň „zeptá se“. Je-li úroveň
     * z dohody, která neplatí pro celou firmu, nese `only_for`, pro koho jen platí (jméno zákazníka, role, skupina): u
     * člověka se tak pozná, co je domluvené jen u něj (živá zkouška 20. 12. 2026, #1618). Pro zákazníka „mluvím jen já“
     * nebo mimo firmu nic, jako u brány. Ve firmě z `CompanyContext::run()` volajícího.
     *
     * @return list<array{area: string, level: string, allows: bool, only_for?: string}>
     */
    public function overview(RuleTarget $target): array
    {
        return self::unversioned($this->overviewWithVersions($target));
    }

    /**
     * Přehled z {@see overviewWithVersions()} bez ID verzí, v tvaru {@see overview()}.
     *
     * @param  list<array{area: string, level: string, allows: bool, version_id: ?string, only_for?: string}>  $items
     * @return list<array{area: string, level: string, allows: bool, only_for?: string}>
     */
    private static function unversioned(array $items): array
    {
        return array_map(function (array $item): array {
            unset($item['version_id']);

            return $item;
        }, $items);
    }

    /**
     * Jen oblast, úroveň a `allows` (přihrádka Dohody, ta čte jen celou firmu).
     *
     * @param  list<array{area: string, level: string, allows: bool, version_id: ?string, only_for?: string}>  $items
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
     * @return list<array{area: string, level: string, allows: bool, version_id: ?string, only_for?: string}>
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
            $onlyFor = $rule?->onlyFor($this->scopes);
            $overview[] = [
                'area' => $area,
                'level' => $level,
                'allows' => AutonomyKind::grants($level) && in_array($area, $declared, true),
                'version_id' => $rule?->versionId,
                ...($onlyFor === null ? [] : ['only_for' => $onlyFor]),
            ];
        }

        return $overview;
    }

    public function offered(string $area, ?string $personId, ?string $topic = null): array
    {
        $target = $personId === null ? new RuleTarget : $this->customer($personId);
        if ($target === null || $this->areas->autonomySigned($area) || ! in_array($area, $this->types->declared(), true)) {
            return [];
        }
        $layers = $this->rules->layered(AutonomyKind::NAME, $target);
        $own = AreaAgreements::onTopic($layers, $area);
        // Text s tématem drží „zeptej se“ v tématu i v širší oblasti, do které patří, stejně jako brána ({@see agreedLevel()}).
        $spoken = $topic === null ? [] : array_diff($this->areas->covering($topic), [$area]);
        $held = array_any($spoken, function (string $each) use ($layers): bool {
            $rule = AreaAgreements::onTopic($layers, $each);

            return $rule !== null && ! AutonomyKind::grants(AutonomyKind::levelOf($rule->params));
        });
        if ($held || AutonomyKind::grants(self::levelFrom($own))) {
            return [];
        }

        return [
            ...($target->personId === null ? [] : [self::CUSTOMER]),
            // Konkrétnější „zeptej se“ by dohodu firmy u zákazníka karty přebilo a Bára by se ptala dál.
            ...($own === null || $own->scopeType === CompanyScopeType::NAME ? [self::EVERYONE] : []),
        ];
    }

    public function holds(string $area, string $for, ?string $personId): bool
    {
        $target = $for === self::CUSTOMER ? ($personId === null ? null : $this->customer($personId)) : new RuleTarget;

        return $target !== null && AutonomyKind::grants(self::levelFrom(AreaAgreements::onTopic($this->rules->layered(AutonomyKind::NAME, $target), $area)));
    }

    public function lock(ActionContext $context, string $for, ?string $personId): void
    {
        RuleLocks::scope($context, AutonomyKind::NAME, ...self::scopeOf($for, $personId));
    }

    /** @return array{string, string} typ rozsahu a jeho ID */
    private static function scopeOf(string $for, ?string $personId): array
    {
        return $for === self::CUSTOMER && $personId !== null
            ? [PersonScopeType::NAME, PersonMerge::currentId($personId)]
            : [CompanyScopeType::NAME, CompanyContext::active()];
    }

    public function agreement(string $area, string $for, ?string $personId, string $proposalId): AgreeRule
    {
        [$scopeType, $scopeId] = self::scopeOf($for, $personId);
        $replaced = array_find($this->rules->onScope(AutonomyKind::NAME, $scopeType, $scopeId), fn (RuleInEffect $rule): bool => AreaAgreements::topicOf($rule->params) === $area);

        // Větu dohody skládá druh z parametrů sám.
        return new AgreeRule(AutonomyKind::NAME, $scopeType, $scopeId, '', RuleOrigin::Proposal->value, ['level' => AutonomyKind::DO_AND_TELL, 'area' => $area], originRef: $proposalId, supersedes: $replaced?->versionId);
    }

    /** Přísnější ze dvou úrovní podle pořadí {@see AutonomyKind::LEVELS} (od „zeptá se“); `null` nic nemění. */
    private static function stricter(string $level, ?string $other): string
    {
        return $other !== null && array_search($other, AutonomyKind::LEVELS, true) < array_search($level, AutonomyKind::LEVELS, true) ? $other : $level;
    }

    /** Úroveň z dohody; bez dohody výchozí ({@see AutonomyKind::WITHOUT_AGREEMENT}). */
    private static function levelFrom(?RuleInEffect $rule): string
    {
        return $rule === null ? AutonomyKind::WITHOUT_AGREEMENT : AutonomyKind::levelOf($rule->params);
    }

    /** Cíl zákazníka (i sloučeného do jiného), nebo `null`, když ve firmě není nebo je „mluvím jen já“. */
    private function customer(string $personId): ?RuleTarget
    {
        $person = Person::query()->with('roles')->find(PersonMerge::currentId($personId));

        return $person === null || RoomCustomer::silentPerson($person) ? null : RuleTarget::forCustomer($person);
    }
}
