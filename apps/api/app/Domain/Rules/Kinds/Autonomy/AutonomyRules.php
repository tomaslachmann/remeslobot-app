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
 * Povolení oblastí z dohod o samostatnosti ({@see AutonomyKind}, #1446): brána ({@see AreaPermissions}), model
 * ({@see self::forModel()}) i Šuplík čtou totéž. Úroveň pro oblast dá nejkonkrétnější dohoda, která se na oblast vztahuje
 * ({@see self::deciding()}); bez dohody se parťák zeptá.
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
    public function __construct(private RulesInEffect $rules, private ActionAreas $types, private MessageAreas $areas, private ScopeTypes $scopes, private NeverInitiateRules $bans) {}

    public function granted(Actor $actor, string $type, ?string $personId): bool
    {
        return AutonomyKind::grants($this->agreedLevel($actor, $type, $personId) ?? AutonomyKind::WITHOUT_AGREEMENT);
    }

    /**
     * Úroveň dohody, podle které parťák úkon typu `$type` pro zákazníka `$personId` dělá, nebo `null`, když se na oblast
     * typu žádná dohoda nevztahuje (parťák se zeptá) nebo se povolení dát nedá (viz třída). Vlastní zpráva má i téma
     * `$topic` (#2023) a rozhoduje o ní nejkonkrétnější dohoda, která se tématu týká ({@see governing()}). Brána čte jen,
     * jestli úroveň povolí ({@see granted()}), vlastní text i to, jestli dát vědět.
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
            $rule = $this->governing($layers, $area->name(), $topic);

            return $rule === null || ($needsSignature && ! $rule->signed) ? null : AutonomyKind::levelOf($rule->params);
        });
    }

    /**
     * Co model ví o své samostatnosti pro cíl `$target`, na jednom místě pro tah řemeslníka, složku myšlení i čtení člověka
     * a zakázky (#56). `autonomy` jsou jen oblasti, kde smí jednat sama, s úrovní (`do_and_tell`, `alone`); je-li z dohody,
     * která neplatí pro celou firmu, nese `only_for`, pro koho jen platí (živá zkouška 20. 12. 2026, #1618).
     * `never_initiate` jsou oblasti se zákazem sama psát, jen když nějaký platí; v `autonomy` pak nejsou, dvojí údaj o téže
     * oblasti si model vykládal jako rozpor (živá zkouška 25. 12. 2026). „Zeptej se“ tu není: úkon bez povolení dá
     * ke schválení brána a řekne to výsledek nástroje. Tah zákazníka přehled nemá (#586). Celé znění dohod čte Bára
     * druhem záznamů `agreements`. Ve firmě z `CompanyContext::run()` volajícího.
     *
     * @return array{autonomy: list<array{area: string, level: string, only_for?: string}>, never_initiate?: list<string>}
     */
    public function forModel(RuleTarget $target): array
    {
        $forbidden = $this->bans->areas($target);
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
        // Povolení `$area` převezme jen dohodu o ní a „ve všem“. „Zeptej se“ v tématu mimo ni drží dál, ať mluví o čemkoli;
        // v užší oblasti by ho ukončilo, a to je výslovná dohoda řemeslníka, podle které se Bára právě ptá.
        $spoken = $topic === null ? null : $this->deciding($layers, $topic);
        $stays = $spoken !== null && ! AutonomyKind::grants(self::levelFrom($spoken))
            && ($this->crosses($area, $topic) || ! in_array(AreaAgreements::topicOf($spoken->params), [null, $area], true));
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
        return new AgreeRule(AutonomyKind::NAME, $scopeType, $scopeId, '', RuleOrigin::Proposal->value, ['level' => AutonomyKind::DO_AND_TELL, 'area' => $area], originRef: $proposalId, supersedes: $replaced?->versionId,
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
        return array_values(array_filter($onScope, fn (RuleInEffect $rule): bool => AreaAgreements::relation(['level' => AutonomyKind::DO_AND_TELL, 'topic' => $area], $rule->params, 'level', $this->areas) === AgreementRelation::Contradicts));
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
     * Jediná definice, která dohoda z vrstev `$layers` rozhoduje o úkonu oblasti `$area` s tématem `$topic` (vlastní
     * zpráva), v tahu i u Hlídače. Bez tématu (šablona) rozhoduje dohoda o oblasti úkonu.
     *
     * - Téma je `$area` nebo je uvnitř ní (potvrzení přijetí ve zprávách): nejkonkrétnější dohoda o tématu (zakladatel
     *   25. 12. 2026: „Platí nejkonkrétnější dohoda“). Totéž platí uvnitř tématu: nabídky v penězích.
     * - Téma je jinde (zprávy a termíny): dohody se kříží, konkrétnější není žádná a platí přísnější z dohody o `$area`
     *   a z dohody o tématu. Hlas má i dohoda „ve všem“. Bez dohody o `$area` se parťák zeptá, ať o tématu platí cokoli
     *   (`null`); bez dohody o tématu rozhoduje dohoda o `$area`.
     *
     * TODO(#56): rozpor dohod parťák řemeslníkovi řekne a navrhne řešení (zakladatel 26. 12. 2026: „Musí to říct
     * řemeslníkovi a navrhnout řešení“); vlastní ticket.
     *
     * @param  list<RuleInEffect>  $layers
     */
    public function governing(array $layers, string $area, ?string $topic): ?RuleInEffect
    {
        if (! $this->crosses($area, $topic)) {
            return $this->deciding($layers, $topic ?? $area);
        }
        $own = $this->deciding($layers, $area);
        $spoken = $this->deciding($layers, (string) $topic);

        return $own === null || $spoken === null ? $own : self::stricter($spoken, $own);
    }

    /** Je téma `$topic` mimo oblast úkonu `$area`: není to ona ani její část ({@see MessageAreas::covering()})? */
    private function crosses(string $area, ?string $topic): bool
    {
        return $topic !== null && ! in_array($area, $this->areas->covering($topic), true);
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
