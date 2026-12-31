<?php

namespace App\Domain\Proposals\Types\Approval\Agreements;

use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Rules\Preview\AgreementPreview;
use App\Domain\Rules\Preview\PreviewedCrossing;
use App\Support\Tenancy\CompanyContext;

/** Otázka karty dohod na jeden střet. Ve firmě z kontextu. */
final readonly class CrossingQuestion
{
    /** Karta s jedinou dohodou, za její větou (schválil zakladatel 29. 12. 2026). */
    private const string SINGLE = 'Tohle se kříží s naší dohodou „%2$s“ Mám v tom jednat %3$s, nebo se ptát dál?';

    /** Karta s víc dohodami: která z nich se kříží s platnou. TODO(#2538): návrh znění, čeká na schválení. */
    private const string AGREED = '„%1$s“ se kříží s naší dohodou „%2$s“ Mám v tom jednat %3$s, nebo se ptát dál?';

    /** Kříží se dvě dohody z téže karty. TODO(#2538): návrh znění, čeká na schválení. */
    private const string BOTH_NEW = '„%1$s“ se kříží s „%2$s“ Mám v tom jednat %3$s, nebo se ptát dál?';

    public function __construct(private AssistantPersonas $personas) {}

    public function of(PreviewedCrossing $crossing, AgreementPreview $card): string
    {
        [$one, $other] = $crossing->agreements;

        return sprintf(
            count($card->agreements) === 1 ? self::SINGLE : ($one->saidWith($other) ? self::BOTH_NEW : self::AGREED),
            $one->sentence,
            $other->sentence,
            $this->personas->of(CompanyContext::active())->gender->pick('sama', 'sám'),
        );
    }
}
