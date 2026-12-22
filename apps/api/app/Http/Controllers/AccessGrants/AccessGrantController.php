<?php

namespace App\Http\Controllers\AccessGrants;

use App\Domain\AccessGrants\AccessGrants;
use App\Domain\AccessGrants\Actions\DeclineAccess;
use App\Domain\AccessGrants\Actions\GrantAccess;
use App\Domain\AccessGrants\Actions\RevokeAccess;
use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Types\Question\Contents\AccessOffer\OpenAccessOffer;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Responses\ActionFailure;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Přístupy přihlášeného uživatele (#77) pro kartu nabídky (#1635) a vypínače v Účtu (#1636). Přístup
 * telefonu (oznámení, kalendář, kontakty) patří uživateli, přesměrování hovorů celé firmě. Stav `none`
 * = ještě nenabídnutý ani neudělený; `snoozed_until` jen u `declined` a `revoked` (klid 14 dní po „Teď ne“ i po odebrání). Cizí firma je 404,
 * neznámý druh 422 `unknown_access_kind`.
 */
final class AccessGrantController extends Controller
{
    /**
     * Všechny druhy přístupu v pořadí pro Účet. `scope`: `member` = přístup telefonu uživatele, `company` = společný
     * pro firmu (přesměrování hovorů; vypínač přepne celé firmě a změnit ho může i jiný člen).
     *
     * @response array{grants: list<array{kind: string, state: 'none'|'offered'|'granted'|'declined'|'revoked', snoozed_until: string|null, scope: 'member'|'company'}>}
     */
    public function index(AccessGrants $grants): JsonResponse
    {
        return response()->json(['grants' => $grants->of(UserContext::active())])->header('Cache-Control', 'no-store, private');
    }

    /**
     * Udělí přístup: „Povolit“ na kartě nebo zapnutý vypínač, až když oprávnění dal telefon. Jen uživatel sám.
     *
     * @response array{kind: string, state: 'none'|'offered'|'granted'|'declined'|'revoked', snoozed_until: string|null}
     *
     * @throws Rejection
     */
    public function grant(Request $request, Actions $actions, OpenAccessOffer $offer, string $company, string $kind): JsonResponse
    {
        $tradesman = Actor::tradesman($company, UserContext::active());
        // Čeká-li karta nabídky, udělení je odpověď na ni a Bára se o něm dozví z jejího výsledku. Pod výslovným stropem
        // (jako příkaz karty) to v logu není úkon v aplikaci, takže ho nedostane podruhé (#2204).
        $actor = $offer->waiting(UserContext::active(), $kind) ? $tradesman->under(VerdictCeiling::explicit()) : $tradesman;
        $response = $this->run($request, $actions, $actor, new GrantAccess($kind));
        // Vypínač v Účtu u nabídnutého přístupu (#1636): čekající kartu nabídky vyřídí jako ťuknutí na „Povolit“.
        $offer->allowed($tradesman, $kind, RequireIdempotencyKey::key($request));

        return $response;
    }

    /**
     * „Teď ne“: stav `declined` a 14 dní se parťák na přístup neptá. Udělený přístup se vypíná odebráním (422 `access_already_granted`).
     *
     * @response array{kind: string, state: 'none'|'offered'|'granted'|'declined'|'revoked', snoozed_until: string|null}
     *
     * @throws Rejection
     */
    public function decline(Request $request, Actions $actions, string $company, string $kind): JsonResponse
    {
        return $this->run($request, $actions, Actor::tradesman($company, UserContext::active()), new DeclineAccess($kind));
    }

    /**
     * Odebere přístup (vypínač v Účtu) a smaže data, která parťák přístupem dostal (u kontaktů hashe).
     *
     * @response array{kind: string, state: 'none'|'offered'|'granted'|'declined'|'revoked', snoozed_until: string|null}
     *
     * @throws Rejection
     */
    public function revoke(Request $request, Actions $actions, string $company, string $kind): JsonResponse
    {
        return $this->run($request, $actions, Actor::tradesman($company, UserContext::active()), new RevokeAccess($kind));
    }

    /** @throws Rejection */
    private function run(Request $request, Actions $actions, Actor $actor, Action $action): JsonResponse
    {
        $result = $actions->run($actor, $action, RequireIdempotencyKey::key($request));
        if (! $result->ok()) {
            throw ActionFailure::rejection($result);
        }

        return response()->json($result->data);
    }
}
