<?php

namespace App\Domain\Rules\Authorization;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\GrantReplacesSignature;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\Target;
use App\Support\Tenancy\CompanyContext;

/**
 * Rozhodnutí dohod o úkonu, který popisuje jen typ akce: povolení oblastí pro bránu ({@see AreaPermissions}) i pro
 * nástroj, který se ptá za typ (vlastní text, šablona). Oblast typu je z registru ({@see ActionAreas}), nikdy od modelu.
 *
 * Kdykoli úkon z dohod povolení dostat nemůže, platí rozhodnutí bez dohody: typ bez oblasti (rozhodne o něm třída
 * rizika jako bez povolení; změna ceníku a mazání oblast nemají), aktér bez firmy a akce s podpisem
 * ({@see RequiresSignature}), kterou povolení nahradit nesmí ({@see GrantReplacesSignature}; zakladatel 5. 11. 2026,
 * #275; review #1804 S2).
 * TODO(#596): parťák za uživatele (`Actor::assistantFor`) nesmí dostat víc, než smí uživatel sám.
 */
final readonly class TypeAuthorization implements AreaPermissions
{
    public function __construct(private Authorization $authorization, private ActionAreas $types) {}

    public function granted(Actor $actor, string $type, array $targets, Effect $effect = Effect::Internal): bool
    {
        return $this->decide($actor, $type, $targets, $effect)->allowed();
    }

    /**
     * Rozhodnutí o úkonu typu `$type`, který se týká entit `$targets` a který Bára dělá sama. Účinek `$effect` říká,
     * jestli je to zpráva ven; `$topics` jsou témata jejího obsahu (u vlastního textu je označila ona, #2023). Zpráva
     * typu, o které volající víc neřekne, mluví o oblasti toho typu.
     *
     * @param  class-string  $type
     * @param  list<Target>  $targets
     * @param  list<Topic>|null  $topics
     */
    public function decide(Actor $actor, string $type, array $targets, Effect $effect = Effect::Internal, ?array $topics = null): Decision
    {
        $act = $this->act($type, $targets, $effect, $topics);

        return $act === null || $actor->companyId === null
            ? Decision::withoutAgreement()
            : CompanyContext::run($actor->companyId, fn (): Decision => $this->authorization->decide($act));
    }

    /**
     * Úkon typu `$type`, o kterém dohody rozhodují; `null`, když z nich povolení dostat nemůže. `$area` je oblast, kterou
     * typu bez vlastní oblasti dává ten, kdo o úkonu ví víc (potvrzení podržení z karty je o termínech).
     *
     * @param  class-string  $type
     * @param  list<Target>  $targets
     * @param  list<Topic>|null  $topics
     */
    public function act(string $type, array $targets, Effect $effect = Effect::Internal, ?array $topics = null, ?string $area = null): ?Act
    {
        $area ??= $this->types->of($type)?->name();
        $needsSignature = is_a($type, RequiresSignature::class, true);

        return $area === null || ($needsSignature && ! is_a($type, GrantReplacesSignature::class, true))
            ? null
            : new Act($effect, Initiator::Assistant, $area, $topics ?? ($effect === Effect::Outward ? [new Topic($area, trusted: true)] : []), $targets, $needsSignature);
    }

    /** Totéž pro skutečnou akci, s cíli jako brána ({@see RiskPolicy::reach()}). */
    public function actOf(Action $action, ?string $area = null): ?Act
    {
        $reach = RiskPolicy::reach($action);

        return $reach === null ? null : $this->act($action::class, $reach[0], $reach[1], area: $area);
    }
}
