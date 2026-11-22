<?php

namespace App\Http\Controllers\CustomerPortal;

use App\Domain\CustomerPortal\PortalLinks;
use Illuminate\Http\Response;

/**
 * Portál zákazníka (CONTEXT: Portál, ADR 0047): stránka zakázky z osobního odkazu. Co ukázat, čte
 * modul portálu jen z odkazu. Neplatný odkaz (neznámý, odvolaný, prošlý, zkrácený) dá vždy
 * stejnou stránku s výzvou napsat řemeslníkovi a neřekne, proč neplatí.
 *
 * Token je v URL: hlavičky proti cache, předání adresy a indexování dává trasa (`KeepUrlPrivate`),
 * stránky nenačítají nic z cizích domén. Trasa běží bez skupiny `web`: portál nemá relaci ani
 * cookie, platnost odkazu se ověřuje při každém požadavku.
 */
final readonly class CustomerPortalController
{
    public function __construct(private PortalLinks $links) {}

    public function show(string $token): Response
    {
        $page = $this->links->page($token);

        return $page === null ? response()->view('portal.invalid', [], 404) : response()->view('portal.page', ['page' => $page, 'token' => $token]);
    }
}
