<?php

namespace App\Domain\Actions\Risk\RequestUntilGranted;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGrantedRisk;
use App\Domain\Actions\Risk\RiskClass;
use App\Domain\Actions\Risk\RiskDecision;
use Closure;

/**
 * Žádost, která sama čeká na řemeslníka (podržení termínu). Parťák v rozhovoru se zákazníkem ji
 * bez povolení oblasti provede rovnou, protože výsledek čeká na řemeslníka a ten ho potvrdí, navrhne
 * jiný čas, nebo odmítne; návrh „smím podržet?“ před ní nevzniká (rozhodnutí manažera G1 k #345
 * podle tabulky #27 schválené zakladatelem: „podržet zaměření ve volném čase | čeká na řemeslníka“).
 * S povolením oblasti se provede jako závazek a řemeslník dostane zprávu (zakladatel 3. 11. 2026 k PR
 * #348: „Rovnou domluvený“). Rovnou ji parťák provede i jako úkon, o kterém řemeslník už rozhodl:
 * zákazník přijme čas, který řemeslník sám schválil (ADR 0041, upřesnění z #1083), nebo jako přání zákazníka o vlastní
 * čekající žádosti, které nic neslibuje: odvolá ji (#1210, zakladatel 18. 11. 2026: „Bára uvolní a řekne to
 * (Recommended)“); hranici hlídá akce.
 *
 * Pod stropem brány s povolením jiného typu (`Actor::actsWithGrant()`) bez vlastního povolení se
 * neprovede: modul strany by z ní jinak udělal závazek bez povolení (review #348, kolo 2, L2).
 * Pod stropem brány bez povolení zůstává žádostí, i když ho akce sama má („jednej sama“ jen na její zakázce, #2537): brána
 * nevěděla jistě, které zakázky se volání týká, a takové povolení nic nepustí.
 * Parťák za uživatele se ptá jako u {@see ConfirmUntilGrantedRisk} (nabídka zákazníkovi je
 * závazek); řemeslník, systém i zákazník přes odkaz ji provedou rovnou, co smí, hlídá akce.
 */
final readonly class RequestUntilGrantedRisk implements RiskClass
{
    public function __construct(private ConfirmUntilGrantedRisk $untilGranted = new ConfirmUntilGrantedRisk) {}

    public function name(): string
    {
        return 'request_until_granted';
    }

    public function markers(): array
    {
        return [RequestUntilGranted::class];
    }

    public function decide(Actor $actor, Closure $granted): RiskDecision
    {
        if ($actor->kind !== ActorKind::Assistant || $actor->actsForUser()) {
            return $this->untilGranted->decide($actor, $granted)->as($this->name());
        }
        if (($actor->ceiling === null || $actor->actsWithGrant()) && $granted()) {
            return RiskDecision::executeAndNotify($this->name());
        }

        return $actor->actsWithGrant() ? RiskDecision::propose($this->name()) : RiskDecision::execute($this->name());
    }
}
