<?php

namespace App\Domain\Rules\Authorization;

use App\Domain\Actions\Actor;
use App\Domain\Actions\GrantReplacesSignature;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Actions\Risk\AreaPermissions;
use App\Support\Tenancy\CompanyContext;
use Closure;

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

    public function granted(Actor $actor, string $type, ?string $personId): bool
    {
        return $this->ofGate($actor, $type, $personId)->allowed();
    }

    /**
     * Rozhodnutí o úkonu typu `$type`, jak ho vidí brána: zápis v systému u zákazníka `$personId` ({@see Act::ofArea()}).
     * Čte ho brána ({@see granted()}) i oznámení po úkonu, který pustila.
     *
     * @param  class-string  $type
     */
    public function ofGate(Actor $actor, string $type, ?string $personId): Decision
    {
        return $this->decide($actor, $type, fn (string $area, bool $needsSignature): Act => Act::ofArea($area, $personId, $needsSignature));
    }

    /**
     * Rozhodnutí o úkonu typu `$type`. Úkon složí volající z oblasti typu a z toho, jestli typ chce podpis: brána zápis
     * v systému ({@see Act::ofArea()}), nástroj zprávu, kterou Bára zahajuje sama, se vším, co o ní ví (téma, zakázka,
     * dotčení lidé, jistota rozsahu; {@see Act::initiatedMessage()}).
     *
     * @param  class-string  $type
     * @param  Closure(string, bool): Act  $act
     */
    public function decide(Actor $actor, string $type, Closure $act): Decision
    {
        $area = $this->types->of($type)?->name();
        $needsSignature = is_a($type, RequiresSignature::class, true);
        if ($area === null || $actor->companyId === null || ($needsSignature && ! is_a($type, GrantReplacesSignature::class, true))) {
            return Decision::withoutAgreement();
        }

        return CompanyContext::run($actor->companyId, fn (): Decision => $this->authorization->decide($act($area, $needsSignature)));
    }
}
