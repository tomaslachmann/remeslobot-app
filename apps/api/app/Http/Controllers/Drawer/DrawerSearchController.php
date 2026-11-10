<?php

namespace App\Http\Controllers\Drawer;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Drawer\Searches\Actions\CancelDrawerSearch;
use App\Domain\Drawer\Searches\Actions\StartDrawerSearch;
use App\Domain\Drawer\Searches\DrawerSearch;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Requests\Drawer\StartDrawerSearchRequest;
use App\Http\Resources\Drawer\DrawerSearchResource;
use App\Http\Responses\ActionFailure;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Hledání ze Šuplíku (#848, CONTEXT: Hledání v šuplíku): řemeslník se z lišty zeptá Báry a ona mu
 * odpoví tam, krátkou větou a záznamy pod ní; do rozhovoru odpověď nejde (zakladatel 4. 11. 2026:
 * „platí kolo 12“). Hledání vidí jen ten, kdo se ptal: cizí firma i kolega dostanou 404.
 * Kde Bára zrovna hledá, čte aplikace dotazem na stav, stream k hledání není.
 */
final class DrawerSearchController extends Controller
{
    /**
     * Řemeslník se zeptá Báry z lišty v Šuplíku.
     *
     * Ptát se mohou všichni aktivní členové firmy.
     *
     * `question` je otázka, jak ji napsal nebo nadiktoval, `section` přihrádka, ve které u toho
     * je; bez ní se ptá z celého šuplíku. Odpověď je založené hledání ve stavu `searching`;
     * Bára odpovídá na pozadí a aplikace se na stav ptá přes `GET …/drawer/searches/{search}`.
     * Opakovaný požadavek se stejným klíčem druhé hledání nezaloží a vrátí to první tak, jak je
     * na tom teď: když Bára mezitím odpověděla, už ve stavu `done` s její větou.
     *
     * @throws Rejection
     */
    public function start(StartDrawerSearchRequest $request, Actions $actions, string $company): DrawerSearchResource
    {
        $userId = UserContext::active();
        $result = $actions->run(
            Actor::tradesman(strtolower($company), $userId),
            new StartDrawerSearch($userId, $request->question(), $request->section()),
            RequireIdempotencyKey::key($request),
        );
        if (! $result->ok()) {
            throw ActionFailure::rejection($result);
        }

        // Akce hledání právě založila (nebo ho vrátil klíč z telefonu); čte se jménem toho, kdo se ptal.
        return new DrawerSearchResource(DrawerSearch::query()->find($result->data['search_id']) ?? throw new LogicException('Výsledek StartDrawerSearch nese search_id hledání.'));
    }

    /**
     * Řemeslník hledání zruší křížkem v liště.
     *
     * Zrušit ho může jen ten, kdo se ptal; hledání kolegy i jiné firmy je 404. Odpověď je hledání
     * po zrušení ve stavu `cancelled`, bez odpovědi Báry. Hledání, které mezitím skončilo, se
     * nezmění a vrátí se, jak je. Opakovaný požadavek se stejným klíčem nic znovu neprovede.
     *
     * @throws Rejection
     */
    public function cancel(Request $request, Actions $actions, string $company, string $search): DrawerSearchResource
    {
        $id = strtolower($search);
        $result = $actions->run(Actor::tradesman(strtolower($company), UserContext::active()), new CancelDrawerSearch($id), RequireIdempotencyKey::key($request));

        if (! $result->ok()) {
            throw ActionFailure::rejection($result);
        }

        return new DrawerSearchResource(DrawerSearch::query()->find($id) ?? throw new NotFoundHttpException);
    }

    /**
     * Jak je hledání na tom a co Bára odpověděla.
     *
     * Číst ho může jen ten, kdo se ptal; hledání kolegy i jiné firmy je 404.
     *
     * `state` je `searching`, dokud Bára hledá, `done` po odpovědi, `failed`, když to nedohledala,
     * a `cancelled` po zrušení. `status_text` je věta, kterou Bára naposledy řekla o tom, kde
     * zrovna hledá; `null`, dokud nic neřekla (úvodní „Hledám v …“ skládá aplikace z názvu
     * přihrádky). `answer` je `null`, dokud Bára neodpověděla: `sentence` je její věta a `records`
     * záznamy, ze kterých ji má, ve tvaru řádku výpisu záznamů. I u `failed` nese `answer` větu,
     * ať to řemeslník zkusí říct jinak.
     */
    public function show(string $company, string $search): DrawerSearchResource
    {
        $found = DrawerSearch::query()->find(strtolower($search)) ?? throw new NotFoundHttpException;

        return new DrawerSearchResource($found->caughtUp());
    }
}
