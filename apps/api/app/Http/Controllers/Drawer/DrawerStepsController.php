<?php

namespace App\Http\Controllers\Drawer;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Drawer\Sections\StepLog\StepLog;
use App\Domain\Steps\Undo\StepUndos;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Requests\Drawer\DrawerDaysRequest;
use App\Http\Requests\Drawer\DrawerStepsRequest;
use App\Http\Resources\Drawer\DrawerSilentDaysResource;
use App\Http\Resources\Drawer\DrawerStepPageResource;
use App\Http\Resources\Drawer\DrawerStepResource;
use App\Http\Responses\ActionFailure;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Přihrádka Co udělala Bára (#291): deník kroků parťáka, vrácení kroku (#1549) a mlčení složené za den (#197). */
final class DrawerStepsController extends Controller
{
    public function __construct(private readonly StepLog $log) {}

    /**
     * Kroky parťáka po stránkách, od nejnovějšího.
     *
     * Číst je mohou všichni aktivní členové firmy.
     *
     * Deník ukazuje, co parťák udělal, navrhl a zahodil, a stejně jako přihrádka Dny jen kroky z rozhovoru
     * řemeslníka: kroky a kroky návrhů, na které jeho rozhovor ukazuje. Kroky z rozhovoru kolegy tu nejsou,
     * stejně jako odchozí zprávy bez návrhu. `step_kind`
     * vybere jen jeden druh kroků. `count` je počet všech kroků výběru, ne jen na stránce, a `days`
     * počet kroků výběru za celý den firmy u každého dne na stránce. Další
     * stránku načte `cursor` z `next_cursor` (krok, před kterým se pokračuje); `null` znamená poslední
     * stránku. Zprávu, která ještě neodešla, jde vrátit podle `message.undo_until` stejně jako v místnosti;
     * jiný krok s `undoable` vrátí `POST …/drawer/steps/{step}/undo`.
     */
    public function index(DrawerStepsRequest $request): DrawerStepPageResource
    {
        return new DrawerStepPageResource($this->log->page($request->stepKind(), $request->limit(), $request->cursor()));
    }

    /**
     * Dny, kdy Bára zvažovala, po stránkách, od nejnovějšího: mlčení složené za den.
     *
     * Číst je mohou všichni aktivní členové firmy.
     *
     * Bára přemýšlí i sama od sebe a většinou mlčí. Každý den, kdy aspoň jednou zvažovala, je jeden řádek: kolikrát
     * zvažovala (`considered`) a kolikrát z toho mlčela nebo si věc odložila (`silent`); rozbalí se na jednotlivá
     * rozhodnutí `silent` a `revisit` s tím, nad kým zvažovala, důvodem ze stálého výčtu, poznámkou a časem, kdy se
     * podívá znovu. Den bez zvažování tu není. Když zvažování skončilo krokem, je ten krok ve výpisu deníku a nese
     * `thinking`. Mlčení nemá místo v rozhovoru, takže ho na rozdíl od kroků vidí každý člen stejně. Další stránku
     * načte `cursor` z `next_cursor` (den, před kterým se pokračuje); `null` znamená poslední stránku.
     */
    public function silence(DrawerDaysRequest $request): DrawerSilentDaysResource
    {
        return new DrawerSilentDaysResource($this->log->silence($request->limit(), $request->cursor()));
    }

    /**
     * Vrátí krok deníku.
     *
     * Vrátit ho mohou všichni aktivní členové firmy.
     *
     * Vrací se tímtéž příkazem, jakým by to udělala Bára: zápis nákladu se zruší, zrušený náklad obnoví a doložená
     * účtenka od nákladu odpojí. O tom, jestli krok vrátit jde, rozhoduje server podle toho, jak to teď je (`undoable`
     * v deníku); když nejde, je to odmítnutí `step_not_undoable` s větou pro řemeslníka. Zpráva zákazníkovi se tudy
     * nevrací (`POST …/rooms/{room}/messages/{message}/undo`). Vrácení samo krok do deníku nepřidává; řádek
     * vráceného kroku ukáže, jak to teď je (`cost.cancelled`). Krok, který čtenář v deníku nevidí, i krok jiné firmy je
     * 404. Opakovaný požadavek se stejným `Idempotency-Key` nic znovu neprovede a vrátí krok, jak je teď. Odpověď je
     * krok ve tvaru deníku po vrácení.
     *
     * @throws Rejection
     */
    public function undo(Request $request, Actions $actions, StepUndos $undos, string $company, string $step): DrawerStepResource
    {
        $company = strtolower($company);
        $id = strtolower($step);
        $actor = Actor::tradesman($company, UserContext::active());
        $key = RequireIdempotencyKey::key($request);
        $entry = $this->log->entry($id);
        if ($entry === null) {
            throw new NotFoundHttpException;
        }
        $undo = $undos->of($entry->step) ?? throw new Rejection(StepUndos::NOT_UNDOABLE, StepUndos::NOT_UNDOABLE_TEXT);
        $action = $undo->action($entry->step);
        // Opakování po vrácení: krok už vrátit nejde, výsledek je uložený u klíče. Týž klíč u jiného kroku je jiný
        // požadavek (`idempotency_key_reused`), ne opakování.
        /** @var array<string, mixed> $input */
        $input = $action === null ? [] : get_object_vars($action);
        $result = $action === null ? null : $actions->completedWith($actor, $action::class, $key, $input);
        if ($result === null) {
            $refusal = $undos->refusal($entry->step);
            if ($refusal !== null || $action === null) {
                throw new Rejection(StepUndos::NOT_UNDOABLE, $refusal ?? StepUndos::NOT_UNDOABLE_TEXT);
            }
            $result = $actions->run($actor, $action, $key);
        }
        if (! $result->ok()) {
            throw ActionFailure::rejection($result);
        }

        // Akce otevřela vlastní transakci; krok pro odpověď se čte v kontextu téže firmy.
        return new DrawerStepResource(CompanyContext::run($company, fn () => $this->log->entry($id) ?? throw new NotFoundHttpException));
    }
}
