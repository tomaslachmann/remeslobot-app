<?php

namespace App\Domain\CustomerPortal\Messages;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;

/**
 * Tvrzení šablony „odkaz do portálu“ (#277, sdílené s nabídkou #1530): adresa nově vydaného odkazu do portálu zakázky
 * pro jejího zákazníka. Jediné tvrzení, které nese text: adresu nesložil model ani nepřišla zvenku, vzniká jen
 * z tokenu, který právě vydal {@see PortalLinks::issue()} (CSPRNG, ADR 0047), proto je konstruktor soukromý
 * a jediná továrna odkaz vydá sama (výjimku hlídá `OutboundBoundaryTest`). Token se mimo adresu nikam neukládá:
 * zákazník ho dostane jen v textu zprávy.
 */
final readonly class PortalLinkClaim implements TemplateClaim
{
    private function __construct(public string $url) {}

    /**
     * Vydá nový odkaz do portálu zakázky `$jobId` pro člověka `$personId` (starší odkazy platí dál) a vrátí jeho adresu.
     *
     * @throws Rejection vydání odmítla akce (člověk mimo zakázku, sloučený člověk, třída rizika)
     */
    public static function issued(PortalLinks $links, Actor $actor, string $jobId, string $personId): self
    {
        return new self(route('portal.show', ['token' => $links->issue($actor, $jobId, $personId)]));
    }
}
