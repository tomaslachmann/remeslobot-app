<?php

namespace App\Http\Controllers\CustomerPortal;

use App\Domain\CustomerPortal\Documents\PortalDocuments;
use App\Domain\CustomerPortal\Openings\PortalOpenings;
use App\Domain\CustomerPortal\Page\PortalPage;
use App\Domain\CustomerPortal\PortalLinks;
use App\Http\Controllers\Documents\DocumentPdfController;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Portál zákazníka (CONTEXT: Portál, ADR 0047): stránka zakázky z osobního odkazu. Co ukázat, čte
 * modul portálu jen z odkazu. Neplatný odkaz (neznámý, odvolaný, prošlý, zkrácený) dá vždy
 * stejnou stránku s výzvou napsat řemeslníkovi a neřekne, proč neplatí. Zobrazení stránky zapíše
 * předmětům, které ukazuje, první otevření („otevřel“, {@see PortalOpenings}, #278).
 *
 * PDF dokladu (#278) je na téže adrese s dotazem `?pdf=<ID dokladu>`, ať token není v HTML (odkaz na stránce je
 * jen dotaz). PDF, které stránka neukazuje nebo které ještě není hotové, vrátí zákazníka na stránku, kde vidí,
 * že se připravuje; z odpovědi nejde poznat, jestli doklad toho ID existuje.
 *
 * Token je v URL: hlavičky proti cache, předání adresy a indexování dává trasa (`KeepUrlPrivate`),
 * stránky nenačítají nic z cizích domén. Trasa běží bez skupiny `web`: portál nemá relaci ani
 * cookie, platnost odkazu se ověřuje při každém požadavku.
 */
final readonly class CustomerPortalController
{
    public function __construct(private PortalLinks $links, private PortalOpenings $openings, private PortalDocuments $documents) {}

    public function show(Request $request, string $token): Response|RedirectResponse|StreamedResponse
    {
        $link = $this->links->open($token);
        $document = $request->query('pdf');
        if ($link !== null && is_string($document)) {
            $pdf = $this->documents->pdf($link, $document);

            return $pdf === null ? redirect()->route('portal.show', ['token' => $token], 303) : DocumentPdfController::stream($pdf);
        }
        $page = $link === null ? null : PortalPage::of($link);
        if ($link === null || $page === null) {
            return response()->view('portal.invalid', [], 404);
        }
        $this->openings->record($link);

        return response()->view('portal.page', ['page' => $page]);
    }
}
