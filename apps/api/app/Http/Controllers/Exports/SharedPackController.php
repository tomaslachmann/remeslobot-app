<?php

namespace App\Http\Controllers\Exports;

use App\Domain\Exports\Archive\ArchiveStore;
use App\Domain\Exports\Messages\PackLink;
use App\Http\Controllers\Controller;
use App\Http\Middleware\Privacy\KeepUrlPrivate;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Balík pro účetní z odkazu v e-mailu (#1626), bez přihlášení: token v adrese je jediné oprávnění a dá jen ten jeden
 * balík. Neznámý token je 404, prošlý 410; stránka je stejná jako u neplatného odkazu do portálu. Hlavičky proti cache
 * a předání adresy dává trasa ({@see KeepUrlPrivate}).
 */
final class SharedPackController extends Controller
{
    public function __invoke(PackLink $links, ArchiveStore $store, string $token): BinaryFileResponse|Response
    {
        $export = $links->open($token);
        if ($export === null) {
            return response()->view('portal.invalid', [], 404);
        }
        $path = PackLink::available($export) ? $store->find($export->company_id, $export->id) : null;
        if ($path === null) {
            return response()->view('portal.invalid', [], 410);
        }

        return response()->download($path, 'balik-pro-ucetni-'.substr((string) $export->month, 0, 7).'.zip', [
            'Content-Type' => 'application/zip',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
