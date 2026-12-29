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
use App\Domain\Actions\Targets\HasTargets;
use App\Domain\Actions\Targets\Target;
use App\Support\Tenancy\CompanyContext;

/**
 * Rozhodnutí dohod o úkonu, který popisuje jen typ akce: povolení oblastí pro bránu ({@see AreaPermissions}) i pro
 * oznámení po úkonu, který brána pustila. Oblast typu je z registru ({@see ActionAreas}), nikdy od modelu.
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
     * jestli je to zpráva ven; taková zpráva mluví o oblasti typu. Zprávu s vlastními tématy posuzuje {@see Authorization}
     * z jejího úkonu.
     *
     * @param  class-string  $type
     * @param  list<Target>  $targets
     */
    public function decide(Actor $actor, string $type, array $targets, Effect $effect = Effect::Internal): Decision
    {
        $act = $this->act($type, $targets, $effect);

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
     */
    public function act(string $type, array $targets, Effect $effect = Effect::Internal, ?string $area = null): ?Act
    {
        $area ??= $this->types->of($type)?->name();
        $needsSignature = is_a($type, RequiresSignature::class, true);

        return $area === null || ($needsSignature && ! is_a($type, GrantReplacesSignature::class, true))
            ? null
            : new Act($effect, Initiator::Assistant, $area, $effect === Effect::Outward ? [new Topic($area, trusted: true)] : [], $targets, $needsSignature);
    }

    /** Totéž pro skutečnou akci, s cíli jako brána ({@see RiskPolicy::decideAction()}); `null` i u akce, která dohodám neřekne, čeho se týká. */
    public function actOf(Action $action, ?string $area = null): ?Act
    {
        return $action instanceof HasTargets ? $this->act($action::class, $action->targets(), $action->effect(), $area) : null;
    }
}
