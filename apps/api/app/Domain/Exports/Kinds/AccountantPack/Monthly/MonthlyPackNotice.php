<?php

namespace App\Domain\Exports\Kinds\AccountantPack\Monthly;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Exports\Actions\SharePack;
use App\Domain\Exports\Messages\Accountants;
use App\Domain\Rules\Authorization\Inform;
use App\Domain\Rules\Authorization\TypeAuthorization;

/**
 * Jak se o balíku, který Bára složila sama, řemeslník dozví: říkají to dohody o poslání podkladů účetní ({@see SharePack}),
 * stejné, podle kterých ho smí poslat. Účetní, která je jen jedna, může mít dohodu vlastní. Volá se ve firmě balíku.
 */
final readonly class MonthlyPackNotice
{
    public function __construct(private TypeAuthorization $authorization) {}

    public function inform(string $companyId): Inform
    {
        $accountants = Accountants::all();
        $targets = count($accountants) === 1 ? new SharePack('', $accountants[0]->id)->targets() : [];

        return $this->authorization->decide(Actor::system($companyId), SharePack::class, $targets, Effect::Outward)->inform;
    }
}
