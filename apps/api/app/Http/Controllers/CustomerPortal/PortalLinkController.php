<?php

namespace App\Http\Controllers\CustomerPortal;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\CustomerPortal\Sharing\SharedPortalLinks;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class PortalLinkController extends Controller
{
    /**
     * Odkaz do portálu k dokladu, který řemeslník pošle zákazníkovi sám přes Sdílet (#2047).
     *
     * `record_id` je vystavená faktura nebo dobropis, odeslaná nabídka, nebo podepsaný předávací protokol. Vydá se týž
     * odkaz, jaký zákazník dostává ve zprávě s dokladem: odkaz do portálu zakázky dokladu (u dokladu bez zakázky odkaz
     * na jeho člověka). Kdo má odkaz, vidí v portálu doklady zakázky a může přijmout nebo odmítnout nabídku. Odkaz platí,
     * dokud ho nikdo neodvolá, zákazník k zakázce patří a zakázka neskončila před víc než 90 dny; odkaz na člověka,
     * dokud ho nikdo neodvolá. Zákazník k tomu nepotřebuje místnost ani kontakt a nic se mu neposílá.
     *
     * Opakování se stejným `Idempotency-Key` vrátí týž odkaz. Doklad jiné firmy, neexistující doklad, koncept,
     * neodeslaná nabídka i nepodepsaný protokol jsou stejné 404. Zakázka skončená před víc než 90 dny je 422
     * `portal_link_expired`; odkaz na člověka, který teď vydat nejde, je 422 `portal_link_unavailable`. Adresa nese přístup k dokladu: neukládá se a odpověď se necachuje.
     *
     * @throws Rejection|NotFoundHttpException
     */
    public function issue(Request $request, SharedPortalLinks $links, string $company): JsonResponse
    {
        /** @var array{record_id: string} $input */
        $input = $request->validate(['record_id' => ['required', 'uuid']]);
        $actor = Actor::tradesman(strtolower($company), UserContext::active());
        // Stejná 404 jako cizí firma (`company`), ať odpověď neprozradí, jestli doklad existuje.
        $url = $links->issue($actor, strtolower($input['record_id']), RequireIdempotencyKey::key($request)) ?? throw new NotFoundHttpException;

        return response()->json(['url' => $url])->header('Cache-Control', 'no-store, private');
    }
}
