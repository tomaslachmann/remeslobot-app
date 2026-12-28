<?php

namespace App\Domain\Rules\Kinds\Autonomy;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\AreaGrants;
use App\Domain\Rules\Authorization\Precision;
use App\Domain\Rules\Internal\RuleLocks;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\Kinds\NeverInitiate\NeverInitiateRules;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;
use App\Domain\Rules\Scopes\Person\PersonScopeType;
use App\Domain\Rules\Scopes\ScopeTypes;
use App\Support\Tenancy\CompanyContext;

/**
 * Dohody o samostatnosti ({@see AutonomyKind}, #1446) pro ty, kdo je čtou: rozhodnutí o úkonu ({@see AutonomyJudge}),
 * model ({@see self::forModel()}), Šuplík i povolení z karty návrhu ({@see AreaGrants}, #488), které zakládá dohody
 * téhož druhu. Úroveň pro oblast dá nejkonkrétnější dohoda, která se na oblast vztahuje ({@see self::deciding()}); bez
 * dohody se parťák zeptá.
 *
 * Bez zákazníka platí jen dohody firmy. Zákazník „mluvím jen já“ povolení nedostane (rozhodl orchestrátor 5. 12. 2026),
 * stejně jako zákazník, který ve firmě není.
 */
final readonly class AutonomyRules implements AreaGrants
{
    public function __construct(private RulesInEffect $rules, private ActionAreas $types, private MessageAreas $areas, private ScopeTypes $scopes, private NeverInitiateRules $bans, private Precision $precision) {}

    /**
     * Vrstvy dohod o samostatnosti pro zákazníka `$personId`, u úkonu o zakázce i s dohodami na jejím rozsahu (`$jobId`);
     * `null`, když se povolení dát nedá (viz třída). Kdo z nich o úkonu rozhoduje, říká {@see governing()}. Ve firmě
     * z `CompanyContext::run()` volajícího.
     *
     * @return list<RuleInEffect>|null
     */
    public function layersFor(?string $personId, ?string $jobId = null): ?array
    {
        $target = $personId === null ? new RuleTarget : $this->customer($personId);
        if ($target === null) {
            return null;
        }

        return $this->rules->layered(AutonomyKind::NAME, $jobId === null ? $target : $target->forJob($jobId));
    }

    /**
     * Co model ví o své samostatnosti pro cíl `$target`, na jednom místě pro tah řemeslníka, složku myšlení i čtení člověka
     * a zakázky (#56). `autonomy` jsou jen oblasti, kde smí jednat sama (úroveň `act`); je-li z dohody,
     * která neplatí pro celou firmu, nese `only_for`, pro koho jen platí (živá zkouška 20. 12. 2026, #1618).
     * `never_initiate` jsou oblasti se zákazem sama psát, jen když nějaký platí; v `autonomy` pak nejsou, dvojí údaj o téže
     * oblasti si model vykládal jako rozpor (živá zkouška 25. 12. 2026). Oblast, kde zákaz přebíjí přesnější dohoda
     * o samostatnosti ({@see Precision}), zakázaná není. „Zeptej se“ tu není: úkon bez povolení dá
     * ke schválení brána a řekne to výsledek nástroje. Tah zákazníka přehled nemá (#586). Celé znění dohod čte Bára
     * druhem záznamů `agreements`. Ve firmě z `CompanyContext::run()` volajícího.
     *
     * @return array{autonomy: list<array{area: string, level: string, only_for?: string}>, never_initiate?: list<string>}
     */
    public function forModel(RuleTarget $target): array
    {
        $bans = $this->bans->areas($target);
        $layers = $bans === [] ? [] : $this->rules->layered(AutonomyKind::NAME, $target);
        // Zákaz, který v oblasti přebije přesnější dohoda o samostatnosti, zprávu ze šablony nedrží: oblast zakázaná není.
        $forbidden = array_keys(array_filter($bans, function (RuleInEffect $ban, string $area) use ($layers): bool {
            $rule = $this->deciding($layers, $area);

            return $rule === null || ! $this->precision->within($rule, $ban);
        }, ARRAY_FILTER_USE_BOTH));
        $allowed = [];
        foreach ($this->overviewWithVersions($target) as $item) {
            if ($item['allows'] && ! in_array($item['area'], $forbidden, true)) {
                unset($item['allows'], $item['version_id']);
                $allowed[] = $item;
            }
        }

        return ['autonomy' => $allowed, ...($forbidden === [] ? [] : ['never_initiate' => $forbidden])];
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
     * Všechny oblasti v pořadí registru s úrovní pro cíl `$target`, s tím, jestli dnes něco povolí (`allows`: úroveň jednat
     * sama v oblasti, kterou deklaruje aspoň jeden typ úkonu), a s ID verze dohody, ze které úroveň je: přihrádka Dohody
     * podle toho pozná, které dohody přehled skutečně ukazuje, a v pravidlech je neopakuje. Oblast bez dohody je v přehledu
     * také, s úrovní „zeptá se“ a bez ID (rozhodl zakladatel 9. 12. 2026). Dohoda, kterou přehled nepoužil (třeba oblast,
     * kterou server nezná), mezi ID není. Pro zákazníka „mluvím jen já“ nebo mimo firmu nic, jako u brány. Ve firmě
     * z `CompanyContext::run()` volajícího.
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
            $rule = $this->deciding($layers, $area);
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
        $rule = $this->governing($layers, $area, $topic);
        // Povolení `$area` převezme jen dohodu o ní a „ve všem“ (ta je obecnější a přesnější povolení ji přebije).
        // „Zeptej se“ o jiné oblasti drží dál; v užší oblasti by ho povolení ukončilo, a to je výslovná dohoda
        // řemeslníka, podle které se Bára právě ptá.
        $spoken = $topic === null ? null : $this->deciding($layers, $topic);
        $stays = $spoken !== null && ! AutonomyKind::grants(self::levelFrom($spoken)) && ! in_array(AreaAgreements::topicOf($spoken->params), [null, $area], true);
        if ($stays || AutonomyKind::grants(self::levelFrom($rule))) {
            return [];
        }

        return [
            ...($target->personId === null ? [] : [self::CUSTOMER]),
            // Konkrétnější „zeptej se“ by dohodu firmy u zákazníka karty přebilo a Bára by se ptala dál.
            ...($rule === null || $rule->scopeType === CompanyScopeType::NAME ? [self::EVERYONE] : []),
        ];
    }

    public function holds(string $area, string $for, ?string $personId): bool
    {
        $target = $for === self::CUSTOMER ? ($personId === null ? null : $this->customer($personId)) : new RuleTarget;

        return $target !== null && AutonomyKind::grants(self::levelFrom($this->deciding($this->rules->layered(AutonomyKind::NAME, $target), $area)));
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

    public function ends(string $area, string $for, ?string $personId): array
    {
        return array_map(fn (RuleInEffect $rule): string => $rule->sentence, $this->contradicted($area, $this->onScope($for, $personId)));
    }

    public function agreement(string $area, string $for, ?string $personId, string $proposalId): AgreeRule
    {
        [$scopeType, $scopeId] = self::scopeOf($for, $personId);
        $onScope = $this->onScope($for, $personId);
        $replaced = array_find($onScope, fn (RuleInEffect $rule): bool => AreaAgreements::topicOf($rule->params) === $area);

        // Větu dohody skládá druh z parametrů sám.
        return new AgreeRule(AutonomyKind::NAME, $scopeType, $scopeId, '', RuleOrigin::Proposal->value, ['level' => AutonomyKind::ACT, 'area' => $area], originRef: $proposalId, supersedes: $replaced?->versionId,
            ends: array_map(fn (RuleInEffect $rule): string => (string) $rule->versionId, $this->contradicted($area, $onScope)));
    }

    /** @return list<RuleInEffect> platné dohody o samostatnosti přesně na rozsahu povolení `$for` */
    private function onScope(string $for, ?string $personId): array
    {
        return $this->rules->onScope(AutonomyKind::NAME, ...self::scopeOf($for, $personId));
    }

    /**
     * Dohody z `$onScope`, které povolení oblasti `$area` ukončí: užší s jinou úrovní, jako u každé nové dohody
     * ({@see AreaAgreements::relation()}).
     *
     * @param  list<RuleInEffect>  $onScope
     * @return list<RuleInEffect>
     */
    private function contradicted(string $area, array $onScope): array
    {
        return array_values(array_filter($onScope, fn (RuleInEffect $rule): bool => AreaAgreements::relation(['level' => AutonomyKind::ACT, 'topic' => $area], $rule->params, 'level', $this->areas) === AgreementRelation::Contradicts));
    }

    /**
     * Dohoda z vrstev `$layers`, která rozhoduje o oblasti `$area`: o ní samé, nebo o širší, do které patří ({@see AreaAgreements}).
     *
     * @param  list<RuleInEffect>  $layers
     */
    private function deciding(array $layers, string $area): ?RuleInEffect
    {
        return AreaAgreements::onTopics($layers, $this->areas->covering($area));
    }

    /**
     * Která dohoda z vrstev `$layers` rozhoduje o úkonu oblasti `$area` s tématem `$topic` (vlastní zpráva), v tahu i u
     * Hlídače ({@see AreaAgreements::governing()}). Kde se dohody kříží, platí přísnější; dohoda „ve všem“ se s dohodou
     * o `$area` nekříží, je obecnější. Bez dohody o `$area` se parťák zeptá, ať o tématu platí cokoli.
     *
     * @param  list<RuleInEffect>  $layers
     */
    public function governing(array $layers, string $area, ?string $topic): ?RuleInEffect
    {
        return AreaAgreements::governing($layers, $area, $topic, $this->areas, self::stricter(...));
    }

    /**
     * Dohody z vrstev `$layers`, které o úkonu oblasti `$area` s tématem `$topic` mluví, od nejkonkrétnější: ty, mezi
     * kterými se rozhoduje (`decides`; říká to táž funkce jako {@see governing()}, {@see AreaAgreements::weighed()}),
     * i ty, které přebila konkrétnější dohoda. Důvody rozhodnutí
     * je jmenují všechny (ADR 0051, scénář 12).
     *
     * @param  list<RuleInEffect>  $layers
     * @return list<array{rule: RuleInEffect, decides: bool}>
     */
    public function met(array $layers, string $area, ?string $topic): array
    {
        $weighed = AreaAgreements::weighed($layers, $area, $topic, $this->areas);
        $spoken = array_merge(...array_map(fn (string $each): array => $this->areas->covering($each), $this->crosses($area, $topic) ? [$area, (string) $topic] : [$topic ?? $area]));
        $met = array_filter($layers, fn (RuleInEffect $rule): bool => array_any($spoken, fn (string $each): bool => AreaAgreements::overlap(AreaAgreements::topicOf($rule->params), $each)));

        return array_values(array_map(fn (RuleInEffect $rule): array => ['rule' => $rule, 'decides' => in_array($rule, $weighed, true)], $met));
    }

    /** Je téma `$topic` mimo oblast úkonu `$area`: není to ona ani její část ({@see MessageAreas::covering()})? */
    private function crosses(string $area, ?string $topic): bool
    {
        return AreaAgreements::crosses($area, $topic, $this->areas);
    }

    /** Dohoda s přísnější úrovní podle pořadí {@see AutonomyKind::LEVELS} (od „zeptá se“); při shodě `$rule`. */
    private static function stricter(RuleInEffect $rule, RuleInEffect $other): RuleInEffect
    {
        $rank = fn (RuleInEffect $each): int => (int) array_search(self::levelFrom($each), AutonomyKind::LEVELS, true);

        return $rank($other) < $rank($rule) ? $other : $rule;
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
