<?php

namespace App\Domain\Assistant\Gate\Claims;

use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Assistant\Gate\GateCall;
use App\Domain\Assistant\Gate\GateStep;
use App\Domain\Assistant\Gate\StepVerdict;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;

/**
 * Krok brány podle scénáře (sloupec scénáře tabulky, návrh §1.4, §2.3, #625): odpověď zákazníkovi
 * rozhodne podle tvrzení, o která se opírá. Každé tvrzení ověřené scénářem ({@see ReplyClaims})
 * rozhodne třída rizika svého druhu ({@see ClaimKind::riskType()}) za aktéra režimu v rozsahu zákazníka
 * tahu a platí nejpřísnější: cena bez povolení oblasti jde na návrh, s povolením odejde a řemeslník
 * dostane zprávu, odpověď, která nic nového neslibuje, odejde sama. Krok se podle druhu nevětví.
 *
 * Odpověď s tvrzením bez opory krok pustí bez názoru: návrh z ní nevznikne a nástroj ji odmítne
 * podle druhu ({@see ClaimKind::endsTurnWithoutSupport()}): další pokus, nebo předání. Tvrzení mimo
 * scénář tak zákazník neuslyší ani s povolením oblasti (zakladatel 7. 11. 2026: „Nikdy, kritérium
 * přepsat (Recommended)“). Ostatní nástroje krok pustí bez názoru, tvrzení nemají.
 *
 * TODO(#630): „navrhni“ zatím kartu nezaloží: `ReplyCustomerTool::defer()` vrací `null`, takže model
 * dostane chybu, že nástroj jde jen provést, a smí odpověď s cenou zkoušet znovu až do stropu volání
 * režimu. Zákazník cenu bez povolení nedostane ani tak. Kartu a konec tahu po ní přinese #630.
 */
final readonly class ClaimsStep implements GateStep
{
    public function __construct(private RiskPolicy $risk) {}

    public function name(): string
    {
        return 'claims';
    }

    public function decide(GateCall $call): StepVerdict
    {
        if (! $call->tool() instanceof ReplyCustomerTool) {
            return StepVerdict::pass();
        }
        [, $claims] = app(ReplyClaims::class)->of($call->call, $call->turn);
        $verdict = StepVerdict::pass();

        foreach ($claims as $claim) {
            if ($claim['kind'] === null || $claim['support'] === null) {
                return StepVerdict::pass();
            }
            $verdict = $verdict->and(StepVerdict::of($this->risk->decide($call->mode->actor($call->turn), $claim['kind']->riskType(), $call->person())));
        }

        return $verdict;
    }
}
