<?php

namespace App\Http\Controllers\Drawer;

use App\Domain\Drawer\Drawer;
use App\Http\Controllers\Controller;
use App\Http\Resources\Drawer\DrawerResource;

/**
 * Šuplík přihlášeného řemeslníka ve firmě (#287): vstup s posledními dny a přihrádkami.
 */
final class DrawerController extends Controller
{
    /**
     * Vstup do šuplíku: poslední dny po jednom řádku a přihrádky v pevném pořadí.
     *
     * `recent_days` jsou nejvýš tři poslední dny, kdy v rozhovoru řemeslníka byla nějaká věc, od
     * nejnovějšího a včetně dneška (`today`, den firmy v jejím pásmu); den bez věcí se přeskočí.
     * `line` je řádek dne pro řemeslníka: „Dnes · 11 věcí“ u dneška, jinak „středa · 9 věcí“.
     * `sections` je devět přihrádek v pořadí, které se nikdy samo nemění: aplikace je kreslí tak,
     * jak přišly, a neřadí je.
     */
    public function show(Drawer $drawer): DrawerResource
    {
        return new DrawerResource($drawer->entry());
    }
}
