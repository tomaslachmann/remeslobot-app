<?php

namespace App\Domain\Actions\Risk\AlwaysPropose;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirmRisk;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGrantedRisk;
use App\Domain\Actions\Risk\RiskClass;
use App\Domain\Actions\Risk\RiskDecision;
use Closure;

/**
 * Vždy návrh, i v tahu za zákazníka (#1612): oprava zprávy a sleva ze slov řemeslníka. Parťák je nikdy neprovede sám,
 * ani s povolenou oblastí, a vždy z nich vznikne karta pro řemeslníka (zakladatel 3. 11. 2026: slevy vždy na potvrzení;
 * 5. 11. 2026: sleva se nepovoluje nikdy, ani větou; oprava zprávy „Vždy schválení“, #633). Na rozdíl od
 * {@see AlwaysConfirmRisk} parťák v tahu zákazníka neodmítne: návrh je tu cesta, jak řemeslníkova slova dojdou k zákazníkovi.
 *
 * Je to {@see ConfirmUntilGrantedRisk}, jehož povolení nepřijde nikdy: řemeslník, systém i zákazník přes odkaz
 * dopadnou stejně. Na povolení oblasti se modul neptá, takže ho nepustí žádné zařazení do oblasti (#1613) ani jiná
 * implementace povolení.
 */
final readonly class AlwaysProposeRisk implements RiskClass
{
    public function __construct(private ConfirmUntilGrantedRisk $untilGranted = new ConfirmUntilGrantedRisk) {}

    public function name(): string
    {
        return 'always_propose';
    }

    public function markers(): array
    {
        return [AlwaysPropose::class];
    }

    public function decide(Actor $actor, Closure $granted): RiskDecision
    {
        return $this->untilGranted->decide($actor, fn (): bool => false)->as($this->name());
    }
}
