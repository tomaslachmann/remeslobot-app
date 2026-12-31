<?php

namespace App\Domain\Rules\Kinds\Autonomy;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\EntityRef;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\AreaGrants;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\Authorization\Decision;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Initiator;
use App\Domain\Rules\Authorization\Topic;
use App\Domain\Rules\Internal\RuleLocks;
use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\RuleTargets;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;
use App\Domain\Rules\Scopes\ScopeTypes;
use App\Support\Tenancy\CompanyContext;

/**
 * Dohody o samostatnosti ({@see AutonomyKind}, #1446) pro ty, kdo je čtou (o úkonu rozhoduje {@see AutonomyJudge}): model ({@see self::forModel()}), Šuplík i povolení z karty návrhu ({@see AreaGrants}, #488), které zakládá dohody
 * téhož druhu. Úroveň pro oblast dá nejkonkrétnější dohoda, která se na oblast vztahuje ({@see self::deciding()}); bez
 * dohody se parťák zeptá.
 *
 * Bez zákazníka platí jen dohody firmy. Cíl, pro který povolení získat nejde ({@see RuleTarget::$grantable}: zákazník
 * „mluvím jen já“ nebo mimo firmu), přehled ani nabídku povolení nedostane.
 */
final readonly class AutonomyRules implements AreaGrants
{
    public function __construct(private RulesInEffect $rules, private ActionAreas $types, private MessageAreas $areas, private ScopeTypes $scopes, private RuleTargets $targets, private Authorization $authorization) {}

    /**
     * Co model ví o své samostatnosti pro cíl `$target`, na jednom místě pro tah řemeslníka, složku myšlení i čtení člověka
     * a zakázky (#56). `autonomy` jsou jen oblasti, kde smí jednat sama (úroveň `act`); je-li z dohody,
     * která neplatí pro celou firmu, nese `only_for`, pro koho jen platí (živá zkouška 20. 12. 2026, #1618).
     * Obojí je rozhodnutí o zprávě v té oblasti ({@see Authorization}),
     * takže přesnější dohoda platí stejně jako v bráně. Zákaz na zakázce, o které cíl nemluví, tu není. `never_initiate` jsou oblasti se zákazem sama psát, jen když nějaký platí; v `autonomy` pak nejsou, dvojí údaj o téže
     * oblasti si model vykládal jako rozpor (živá zkouška 25. 12. 2026). Střet povolení se zákazem, o kterém řemeslník nerozhodl,
     * není ani jedno: Bára se ptá (#2548). „Zeptej se“ tu není: úkon bez povolení dá
     * ke schválení brána a řekne to výsledek nástroje. Tah zákazníka přehled nemá (#586). Celé znění dohod čte Bára
     * druhem záznamů `agreements`. Ve firmě z `CompanyContext::run()` volajícího.
     *
     * @return array{autonomy: list<array{area: string, level: string, only_for?: string}>, never_initiate?: list<string>}
     */
    public function forModel(RuleTarget $target): array
    {
        $company = $this->targets->company();
        $areas = $this->areas->names();
        $decisions = $this->decisions($target, Effect::Outward);
        [$allowed, $forbidden] = [[], []];
        foreach ($areas as $at => $area) {
            $allows = $decisions[$at]->allowed() && in_array($area, $this->types->declared(), true) ? $decisions[$at]->reason(Execution::Allow) : null;
            if ($allows !== null) {
                $onlyFor = $allows->rule->onlyFor($this->scopes, $company);
                $allowed[] = ['area' => $area, 'level' => AutonomyKind::ACT, ...($onlyFor === null ? [] : ['only_for' => $onlyFor])];
            }
            if ($decisions[$at]->denial() !== null) {
                $forbidden[] = $area;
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
     * sama v oblasti, kterou deklaruje aspoň jeden typ úkonu, a aspoň
     * něco z toho, co povolení pouští, se nekříží s jinou dohodou, {@see ActionAreas::effects()}, {@see Decision::crossing()}), a s ID
     * verze dohody, ze které úroveň je: přihrádka Dohody podle toho pozná, které dohody přehled skutečně ukazuje, a v pravidlech je neopakuje. Oblast bez dohody je v přehledu
     * také, s úrovní „zeptá se“ a bez ID (rozhodl zakladatel 9. 12. 2026). Dohoda, kterou přehled nepoužil (třeba oblast,
     * kterou server nezná), mezi ID není. Pro zákazníka „mluvím jen já“ nebo mimo firmu nic, jako u brány. Ve firmě
     * z `CompanyContext::run()` volajícího.
     *
     * @return list<array{area: string, level: string, allows: bool, version_id: ?string, only_for?: string}>
     */
    public function overviewWithVersions(RuleTarget $target): array
    {
        if (! $target->grantable) {
            return [];
        }
        $layers = $this->rules->layered(AutonomyKind::NAME, $target);
        $declared = $this->types->declared();
        $decisions = [];
        foreach (Effect::cases() as $effect) {
            $decisions[$effect->value] = $this->decisions($target, $effect);
        }
        $overview = [];
        foreach ($this->areas->names() as $at => $area) {
            $rule = $this->deciding($layers, $area);
            $level = self::levelFrom($rule);
            $onlyFor = $rule?->onlyFor($this->scopes, $this->targets->company());
            $overview[] = [
                'area' => $area,
                'level' => $level,
                'allows' => AutonomyKind::grants($level) && in_array($area, $declared, true)
                    && array_any($this->types->effects($area), fn (Effect $effect): bool => $decisions[$effect->value][$at]->crossing() === null),
                'version_id' => $rule?->versionId,
                ...($onlyFor === null ? [] : ['only_for' => $onlyFor]),
            ];
        }

        return $overview;
    }

    /**
     * Rozhodnutí o úkonu Báry s účinkem `$effect` v každé oblasti registru, v jeho pořadí, pro cíl `$target`: přehledy tak
     * říkají totéž, co brána.
     *
     * @return list<Decision>
     */
    private function decisions(RuleTarget $target, Effect $effect): array
    {
        $entities = $target->target->entity->is($this->targets->company()->target->entity) ? [] : [$target->target];
        $acts = array_map(fn (string $area): Act => new Act($effect, Initiator::Assistant, $area, $effect === Effect::Outward ? [new Topic($area, trusted: true)] : [], $entities, $this->areas->autonomySigned($area)), $this->areas->names());

        return $acts === [] ? [] : $this->authorization->decideAll($acts);
    }

    public function offered(string $area, ?EntityRef $entity, ?string $topic = null): array
    {
        $target = $this->grantable($entity);
        if ($target === null || $this->areas->autonomySigned($area) || ! in_array($area, $this->types->declared(), true)) {
            return [];
        }
        $layers = $this->rules->layered(AutonomyKind::NAME, $target);
        $rule = $this->deciding($layers, $topic === null || $this->crosses($area, $topic) ? $area : $topic);
        // Povolení `$area` převezme jen dohodu o ní a „ve všem“. „Zeptej se“ v tématu mimo ni drží dál, ať mluví o čemkoli;
        // v užší oblasti by ho ukončilo, a to je výslovná dohoda řemeslníka, podle které se Bára právě ptá.
        $spoken = $topic === null ? null : $this->deciding($layers, $topic);
        $stays = $spoken !== null && ! AutonomyKind::grants(self::levelFrom($spoken))
            && ($this->crosses($area, $topic) || ! in_array(AreaAgreements::topicOf($spoken->params), [null, $area], true));
        if ($stays || AutonomyKind::grants(self::levelFrom($rule))) {
            return [];
        }

        return [
            ...($entity === null ? [] : [self::CUSTOMER]),
            // Konkrétnější „zeptej se“ by dohodu firmy u zákazníka karty přebilo a Bára by se ptala dál.
            ...($rule === null || $rule->scopeType === CompanyScopeType::NAME ? [self::EVERYONE] : []),
        ];
    }

    public function holds(string $area, string $for, ?EntityRef $entity): bool
    {
        $target = $for === self::CUSTOMER && $entity === null ? null : $this->grantable($for === self::CUSTOMER ? $entity : null);

        return $target !== null && AutonomyKind::grants(self::levelFrom($this->deciding($this->rules->layered(AutonomyKind::NAME, $target), $area)));
    }

    public function lock(ActionContext $context, string $for, ?EntityRef $entity): void
    {
        RuleLocks::scope($context, AutonomyKind::NAME, ...self::scopeOf($for, $entity));
    }

    /** @return array{string, string} typ rozsahu a jeho ID */
    private static function scopeOf(string $for, ?EntityRef $entity): array
    {
        return $for === self::CUSTOMER && $entity !== null
            ? [$entity->type, $entity->id]
            : [CompanyScopeType::NAME, CompanyContext::active()];
    }

    public function ends(AgreeRule $agreement): array
    {
        $ended = array_filter($this->rules->onScope($agreement->kind, $agreement->scopeType, (string) $agreement->scopeId), fn (RuleInEffect $rule): bool => in_array($rule->versionId, $agreement->ends ?? [], true));

        return array_values(array_map(fn (RuleInEffect $rule): string => $rule->sentence, $ended));
    }

    public function agreement(string $area, string $for, ?EntityRef $entity, string $proposalId, ?string $settles = null): AgreeRule
    {
        [$scopeType, $scopeId] = self::scopeOf($for, $entity);
        $onScope = $this->onScope($for, $entity);
        $replaced = array_find($onScope, fn (RuleInEffect $rule): bool => AreaAgreements::topicOf($rule->params) === $area);

        $before = $replaced === null ? [] : array_values(array_map(fn (RuleInEffect $rule): string => (string) $rule->versionId, array_filter($this->rules->everything(), $replaced->settledWith(...))));

        // Větu dohody skládá druh z parametrů sám.
        $grant = fn (string ...$ends): AgreeRule => new AgreeRule(AutonomyKind::NAME, $scopeType, $scopeId, '', RuleOrigin::Proposal->value, ['level' => AutonomyKind::ACT, 'area' => $area], originRef: $proposalId, supersedes: $replaced?->versionId, ends: array_values($ends),
            settles: [...($settles === null ? [] : [$settles]), ...$before]);

        return $grant(...$this->ended($grant()));
    }

    public function lets(AgreeRule $agreement, array $acts): bool
    {
        try {
            // Totéž rozhodnutí jako u příštího úkonu, jen nad dohodami, které by platily po přijetí volby.
            $then = app(Authorization::class, ['rules' => $this->rules->assuming($agreement)]);

            return ! $agreement->needsSignature() && array_all($acts, fn (Act $act): bool => $then->decide($act)->allowed());
        } catch (Rejection) {
            return false;
        }
    }

    /** @return list<RuleInEffect> platné dohody o samostatnosti přesně na rozsahu povolení `$for` */
    private function onScope(string $for, ?EntityRef $entity): array
    {
        return $this->rules->onScope(AutonomyKind::NAME, ...self::scopeOf($for, $entity));
    }

    /**
     * ID dohod, které by zápis povolení `$grant` ukončil, jak je řekne i karta dohody ({@see RulesInEffect::displaced()});
     * povolení, které zapsat nejde, neukončí nic a karta ho nenabídne ({@see self::lets()}).
     *
     * @return list<string>
     */
    private function ended(AgreeRule $grant): array
    {
        try {
            $gone = array_map(fn (RuleInEffect $rule): string => (string) $rule->versionId, $this->rules->assuming($grant)->displaced());
        } catch (Rejection) {
            return [];
        }

        return array_values(array_diff($gone, [$grant->supersedes]));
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

    /** Je téma `$topic` mimo oblast `$area`: není to ona ani její část ({@see MessageAreas::covering()})? */
    private function crosses(string $area, ?string $topic): bool
    {
        return $topic !== null && ! in_array($area, $this->areas->covering($topic), true);
    }

    /** Úroveň z dohody; bez dohody výchozí ({@see AutonomyKind::WITHOUT_AGREEMENT}). */
    private static function levelFrom(?RuleInEffect $rule): string
    {
        return $rule === null ? AutonomyKind::WITHOUT_AGREEMENT : AutonomyKind::levelOf($rule->params);
    }

    /** Cíl entity (bez ní celá firma), nebo `null`, když povolení dostat nemůže: ve firmě není, nebo je „mluvím jen já“. */
    private function grantable(?EntityRef $entity): ?RuleTarget
    {
        $target = $this->targets->of($entity);

        return $target->grantable ? $target : null;
    }
}
