<?php

namespace App\Domain\Exports\Messages;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\People\Names\NameCase;
use App\Domain\Rooms\Outbound\TemplateAreas\AccountantPack\AccountantPackArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;

/**
 * E-mail účetní s odkazem na měsíční balík (#1626). Text nese jen zástupné místo odkazu ({@see PackLink}). Odejde na
 * souhlas s kartou; do „mluvím jen já“ smí, jen když souhlasil řemeslník sám, ne dohoda. Text schvaluje zakladatel před sloučením.
 */
final readonly class PackSentTemplate extends MessageTemplate
{
    public const string NAME = 'accountant_pack_sent';

    public function name(): string
    {
        return self::NAME;
    }

    public function requires(): array
    {
        return [PackClaim::class];
    }

    public function link(): string
    {
        return PackLink::NAME;
    }

    /** Nic neslibuje a myšlení ji neposílá. */
    public function area(): ?string
    {
        return null;
    }

    /**
     * Podklady pro účetní: téma pro dohodu „nikdy nezahajuj“ (#260).
     *
     * @return class-string<TemplateArea>
     */
    public function topic(): string
    {
        return AccountantPackArea::class;
    }

    public function allowedWhenSilent(): bool
    {
        return true;
    }

    public function text(TemplateClaims $claims, AssistantPersona $persona): string
    {
        $pack = $claims->get(PackClaim::class);

        return sprintf(
            'Posílám vám podklady pro účetnictví %s za %s. Stáhnete si je tady: %s Odkaz platí %d dní.%s%s',
            $persona->principal()->in(NameCase::Genitive),
            $pack->spokenMonth(),
            PackLink::PLACEHOLDER,
            PackLink::VALID_DAYS,
            $pack->beforeMonthEnd ? ' Připravené jsou ještě před koncem měsíce, takže v nich nemusí být všechno.' : '',
            $pack->incomplete ? ' Něco v nich chybí, seznam najdete uvnitř.' : '',
        );
    }
}
