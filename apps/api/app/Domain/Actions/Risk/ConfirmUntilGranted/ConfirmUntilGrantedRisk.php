<?php

namespace App\Domain\Actions\Risk\ConfirmUntilGranted;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\RiskClass;
use App\Domain\Actions\Risk\RiskDecision;
use Closure;

/**
 * Peníze nebo závazek: parťák se ptá, dokud mu řemeslník oblast nepovolí. Bez povolení vznikne
 * návrh, který čeká na řemeslníka; s povolením se akce provede a řemeslník dostane zprávu.
 * Řemeslník, systém i zákazník přes odkaz akci provedou rovnou: co smí, hlídá akce sama
 * (zákazník jen svou stranu svého termínu) a pevné hranice. Peníze (doklad, storno, potvrzení
 * platby) jsou na povolení jako ostatní oblasti (zakladatel 3. 11. 2026), slevy vždy na potvrzení.
 *
 * Akce s `RequiresSignature` patří sem: bez povolení z ní vznikne návrh, který řemeslník podepíše.
 * S povolením ji parťák za uživatele provede bez podpisu, jen když to akce deklaruje
 * (`GrantReplacesSignature`); jinak ji `Actions::run` odmítne.
 *
 * Povolení dávají dohody o samostatnosti (`AutonomyRules`, #1446); ty vznikají kartou bez podpisu, proto akce
 * s `RequiresSignature` (i `GrantReplacesSignature`) povolení zatím nedostane nikdy a jde dál na podepsaný návrh.
 * TODO(#58): podepsaná dohoda samostatnosti, teprve ta smí podpis nahradit. Změna ceníku a smazání po povolení
 * jsou nerozhodnuté (zakladatel 5. 11. 2026): do rozhodnutí bez `GrantReplacesSignature`.
 */
final readonly class ConfirmUntilGrantedRisk implements RiskClass
{
    public function name(): string
    {
        return 'confirm_until_granted';
    }

    public function markers(): array
    {
        return [ConfirmUntilGranted::class, RequiresSignature::class];
    }

    public function decide(Actor $actor, Closure $granted): RiskDecision
    {
        if ($actor->kind !== ActorKind::Assistant) {
            return RiskDecision::execute($this->name());
        }

        return $granted() ? RiskDecision::executeAndNotify($this->name()) : RiskDecision::propose($this->name());
    }
}
