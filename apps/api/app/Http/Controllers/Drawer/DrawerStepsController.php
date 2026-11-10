<?php

namespace App\Http\Controllers\Drawer;

use App\Domain\Drawer\Sections\StepLog\StepLog;
use App\Http\Controllers\Controller;
use App\Http\Requests\Drawer\DrawerStepsRequest;
use App\Http\Resources\Drawer\DrawerStepPageResource;

/** Přihrádka Co udělala Bára (#291): deník kroků parťáka, jen ke čtení. */
final class DrawerStepsController extends Controller
{
    public function __construct(private readonly StepLog $log) {}

    /**
     * Kroky parťáka po stránkách, od nejnovějšího.
     *
     * Číst je mohou všichni aktivní členové firmy.
     *
     * Deník ukazuje, co parťák udělal, navrhl a zahodil: kroky návrhů, které člen vidí ve výpisu
     * návrhů (ne kroky ze soukromého rozhovoru kolegy), a zprávy zákazníkům bez návrhu. `step_kind`
     * vybere jen jeden druh kroků. `count` je počet všech kroků výběru, ne jen na stránce. Další
     * stránku načte `cursor` z `next_cursor` (krok, před kterým se pokračuje); `null` znamená poslední
     * stránku. Vrátit jde jen zprávu, která ještě neodešla: má `message.undo_until` a vrací se
     * stejně jako v místnosti.
     */
    public function index(DrawerStepsRequest $request): DrawerStepPageResource
    {
        return new DrawerStepPageResource($this->log->page($request->stepKind(), $request->limit(), $request->cursor()));
    }
}
