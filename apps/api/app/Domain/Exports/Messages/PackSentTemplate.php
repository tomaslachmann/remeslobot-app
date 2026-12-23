<?php

namespace App\Domain\Exports\Messages;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\People\Names\NameCase;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;

/**
 * E-mail účetní s odkazem na měsíční balík (#1626). Text nese jen zástupné místo odkazu ({@see PackLink}). Odejde jen na
 * souhlas řemeslníka s kartou, proto smí i do „mluvím jen já“. Text schvaluje zakladatel před sloučením.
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

    public function allowedWhenSilent(): bool
    {
        return true;
    }

    public function text(TemplateClaims $claims, AssistantPersona $persona): string
    {
        $pack = $claims->get(PackClaim::class);

        return sprintf(
            'Posílám vám podklady pro účetnictví %s za %s. Stáhnete si je tady: %s Odkaz platí %d dní.%s',
            $persona->principal()->in(NameCase::Genitive),
            $pack->spokenMonth(),
            PackLink::PLACEHOLDER,
            PackLink::VALID_DAYS,
            $pack->incomplete ? ' Něco v nich chybí, seznam najdete uvnitř.' : '',
        );
    }
}
