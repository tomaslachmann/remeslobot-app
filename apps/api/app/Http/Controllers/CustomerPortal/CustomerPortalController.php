<?php

namespace App\Http\Controllers\CustomerPortal;

use App\Domain\CustomerPortal\CustomerPortalServiceProvider;
use App\Domain\CustomerPortal\Openings\PortalOpenings;
use App\Domain\CustomerPortal\Page\PortalPage;
use App\Domain\CustomerPortal\Pdf\PortalPdf;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Documents\Rendering\RenderedPdfFile;
use App\Http\Controllers\Documents\DocumentPdfController;
use Illuminate\Container\Attributes\Tag;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Portál zákazníka (CONTEXT: Portál, ADR 0047): stránka zakázky z osobního odkazu. Co ukázat, čte
 * modul portálu jen z odkazu. Neplatný odkaz (neznámý, odvolaný, prošlý, zkrácený) dá vždy
 * stejnou stránku s výzvou napsat řemeslníkovi a neřekne, proč neplatí. Zobrazení stránky zapíše
 * předmětům, které ukazuje, první otevření („otevřel“, {@see PortalOpenings}, #278): „odkaz byl otevřen“, ať ho
 * otevře kdokoli, kromě požadavku, který se sám hlásí jako předběžné načtení. Selhání zápisu stránku neshodí.
 *
 * PDF dokladu (#278) i předávacího protokolu (#1579) je na téže adrese s dotazem `?pdf=<ID>`, ať token není v HTML
 * (odkaz na stránce je jen dotaz); který druh záznamu ID patří, řeknou moduly {@see PortalPdf}. PDF, které stránka
 * neukazuje nebo které ještě není hotové, vrátí zákazníka na stránku, kde vidí, že se připravuje; z odpovědi nejde
 * poznat, jestli záznam toho ID existuje.
 *
 * Token je v URL: hlavičky proti cache, předání adresy a indexování dává trasa (`KeepUrlPrivate`),
 * stránky nenačítají nic z cizích domén. Trasa běží bez skupiny `web`: portál nemá relaci ani
 * cookie, platnost odkazu se ověřuje při každém požadavku.
 */
final readonly class CustomerPortalController
{
    /** @param  iterable<PortalPdf>  $pdfs  druhy záznamů s PDF ke stažení ({@see CustomerPortalServiceProvider::PDFS}) */
    public function __construct(private PortalLinks $links, private PortalOpenings $openings, #[Tag(CustomerPortalServiceProvider::PDFS)] private iterable $pdfs) {}

    public function show(Request $request, string $token): Response|RedirectResponse|StreamedResponse
    {
        $link = $this->links->open($token);
        $document = $request->query('pdf');
        if ($link !== null && is_string($document)) {
            $pdf = $this->pdf($link, $document);

            return $pdf === null ? redirect()->route('portal.show', ['token' => $token], 303) : DocumentPdfController::stream($pdf);
        }
        $page = $link === null ? null : PortalPage::of($link);
        if ($link === null || $page === null) {
            return response()->view('portal.invalid', [], 404);
        }
        if (! self::prefetch($request)) {
            try {
                $this->openings->record($link);
            } catch (Throwable $failure) {
                // „Otevřel“ je jen záznam pro řemeslníka: jeho selhání se nahlásí, stránku zákazník dostane vždy.
                report($failure);
            }
        }

        return response()->view('portal.page', ['page' => $page]);
    }

    /** PDF záznamu `$id`, který stránka odkazu ukazuje, od druhu, kterému ID patří; `null`, když žádný. */
    private function pdf(PortalLink $link, string $id): ?RenderedPdfFile
    {
        foreach ($this->pdfs as $source) {
            $pdf = $source->pdf($link, $id);
            if ($pdf !== null) {
                return $pdf;
            }
        }

        return null;
    }

    /**
     * Hlásí se požadavek sám jako předběžné načtení (prohlížeč nebo náhled odkazu stránku jen připravuje, člověk ji
     * neotevřel)? Jen strukturované hlavičky `Purpose`, `Sec-Purpose` a `X-Moz` a metoda `HEAD`; žádný seznam
     * user-agentů (rozhodnutí orchestrátora k review #1775).
     */
    private static function prefetch(Request $request): bool
    {
        $declared = array_map(fn (?string $value): string => strtolower((string) $value), [
            $request->headers->get('Purpose'), $request->headers->get('Sec-Purpose'), $request->headers->get('X-Moz'),
        ]);

        return $request->isMethod('HEAD') || array_filter($declared, fn (string $value): bool => str_contains($value, 'prefetch')) !== [];
    }
}
