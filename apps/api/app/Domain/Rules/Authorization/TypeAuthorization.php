<?php

namespace App\Domain\Rules\Authorization;

use App\Domain\Actions\Actor;
use App\Domain\Actions\GrantReplacesSignature;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Actions\Risk\AreaPermissions;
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

    public function granted(Actor $actor, string $type, ?string $personId): bool
    {
        return $this->decide($actor, $type, $personId)->allowed();
    }

    /**
     * Rozhodnutí o úkonu typu `$type` pro zákazníka `$personId`. `$initiatedMessage` říká, že úkon je zpráva zákazníkovi,
     * kterou Bára zahajuje sama, s tématem `$topic`, které u vlastního textu označila ona (#2023).
     *
     * @param  class-string  $type
     */
    public function decide(Actor $actor, string $type, ?string $personId, bool $initiatedMessage = false, ?string $topic = null): Decision
    {
        $area = $this->types->of($type)?->name();
        $needsSignature = is_a($type, RequiresSignature::class, true);
        if ($area === null || $actor->companyId === null || ($needsSignature && ! is_a($type, GrantReplacesSignature::class, true))) {
            return Decision::withoutAgreement();
        }
        $act = $initiatedMessage
            ? Act::initiatedMessage($area, $topic, false, $personId, needsSignedAgreement: $needsSignature)
            : Act::ofArea($area, $personId, $needsSignature);

        return CompanyContext::run($actor->companyId, fn (): Decision => $this->authorization->decide($act));
    }
}
