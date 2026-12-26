<?php

namespace App\Http\Controllers\Exports;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\Archive\ArchiveStore;
use App\Domain\Exports\CompanyExport;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Resources\Exports\CompanyExportResource;
use App\Http\Responses\ActionFailure;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use LogicException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Odnes si všechno (#71): export dat firmy jako ZIP. Vidí a stahuje ho každý aktivní člen firmy, cizí firma dostane 404.
 */
final class ExportController extends Controller
{
    public const string ARCHIVE_ROUTE = 'companies.exports.archive';

    /** Kód odmítnutí 410: platnost archivu skončila. */
    public const string EXPIRED = 'export_expired';

    /**
     * Spustí export všech dat firmy.
     *
     * Archiv se skládá na pozadí, odpověď je export ve stavu `preparing`; jak je na tom, říká
     * `GET …/exports/{export}`. Když se export firmy už připravuje, druhý nevznikne a vrátí se ten běžící.
     *
     * @throws Rejection
     */
    public function start(Request $request, Actions $actions, string $company): CompanyExportResource
    {
        $result = $actions->run(Actor::tradesman(strtolower($company), UserContext::active()), new StartExport, RequireIdempotencyKey::key($request));
        if (! $result->ok()) {
            throw ActionFailure::rejection($result);
        }

        return new CompanyExportResource(CompanyExport::query()->find($result->data['export_id']) ?? throw new LogicException('Výsledek StartExport nese export_id exportu.'));
    }

    /**
     * Poslední export firmy; `latest` je `null`, když firma o žádný nežádala.
     */
    public function latest(string $company): JsonResponse
    {
        $export = CompanyExport::newest();

        return response()->json(['latest' => $export === null ? null : new CompanyExportResource($export)]);
    }

    /**
     * Jak je export na tom.
     *
     * `state` je `preparing`, dokud se archiv skládá, `ready`, když jde stáhnout, `expired` po 24 hodinách nebo když ho
     * nahradil novější, a `failed`, když se složit nepodařil nebo ho už nemá kdo dokončit: skládá se déle než 2 hodiny,
     * nebo na skládání čeká přes 24 hodin. `download_url` má jen `ready`: podepsaná adresa archivu, která platí do
     * `expires_at` a stahuje se s přihlášením jako ostatní adresy API. `missing` je počet věcí, které se do archivu
     * nedostaly; vyjmenovává je soubor `missing.txt` v něm.
     */
    public function show(string $company, string $export): CompanyExportResource
    {
        return new CompanyExportResource(CompanyExport::query()->find(strtolower($export)) ?? throw new NotFoundHttpException);
    }

    /**
     * Archiv exportu (ZIP) podle odkazu z `download_url`.
     *
     * Adresa bez platného podpisu je 404, stejně jako export jiné firmy. Po 24 hodinách, nebo když export
     * nahradil novější, je odpověď 410 s kódem `export_expired` a archiv se maže; nová data připraví nový export.
     *
     * @throws NotFoundHttpException
     */
    public function archive(Request $request, ArchiveStore $store, string $company, string $export): BinaryFileResponse|JsonResponse
    {
        $found = CompanyExport::query()->find(strtolower($export));
        if ($found === null || $found->state !== CompanyExport::READY || $found->ready_at === null || ! URL::hasCorrectSignature($request, absolute: false)) {
            throw new NotFoundHttpException;
        }
        $path = $found->expired() || ! URL::signatureHasNotExpired($request) ? null : $store->find($found->company_id, $found->id);
        if ($path === null) {
            return response()->json(['code' => self::EXPIRED, 'message' => 'Tenhle odkaz už neplatí. V aplikaci najdeš novější data, nebo si je připrav znovu.'], 410);
        }

        $response = response()->download($path, "export-{$found->ready_at->setTimezone(Company::current()->timezone->name)->toDateString()}.zip", [
            'Content-Type' => 'application/zip',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        // Až po založení: `BinaryFileResponse` se jinak sám označí jako veřejně uložitelný.
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
