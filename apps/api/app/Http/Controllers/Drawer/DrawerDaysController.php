<?php

namespace App\Http\Controllers\Drawer;

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Sections\Days\Days;
use App\Http\Controllers\Controller;
use App\Http\Requests\Drawer\DrawerDaysRequest;
use App\Http\Resources\Drawer\DrawerDayDetailResource;
use App\Http\Resources\Drawer\DrawerDayPageResource;
use App\Support\Tenancy\UserContext;
use App\Support\Time\LocalDate;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Přihrádka Dny (#290): historie po dnech a detail dne, jen ke čtení. Den je den rozhovoru
 * přihlášeného řemeslníka, kolega ve firmě vidí jen svůj.
 */
final class DrawerDaysController extends Controller
{
    public function __construct(private readonly Days $days) {}

    /**
     * Dny s věcmi po stránkách, od nejnovějšího.
     *
     * Číst je mohou všichni aktivní členové firmy.
     *
     * Den je v seznamu, když v rozhovoru řemeslníka byla aspoň jedna věc (co udělal parťák); den bez
     * věcí se přeskočí. Každý den je jeden řádek: `line` je „Dnes · 11 věcí“ u dneška firmy,
     * jinak „středa · 9 věcí“. `count` je počet všech takových dnů, ne jen na stránce. Další
     * stránku načte `cursor` z `next_cursor` (den, před kterým se pokračuje); `null` znamená poslední stránku.
     */
    public function index(DrawerDaysRequest $request): DrawerDayPageResource
    {
        return new DrawerDayPageResource($this->days->page($request->limit(), $request->cursor()));
    }

    /**
     * Detail dne: řádek dne, zastávky a kroky parťáka.
     *
     * Číst ho mohou všichni aktivní členové firmy.
     *
     * `day` je řádek dne jako ve výpisu. `stops` jsou zastávky řemeslníka, tedy jeho proběhlé návštěvy,
     * které ten den zasáhly (nejvýš padesát, od nejstarší; vícedenní návštěva je v každém dni
     * a `date` je její začátek). `steps` jsou kroky parťáka toho dne, které patří do rozhovoru řemeslníka: kroky návrhů, na které jeho rozhovor ukazuje (kdykoli), a kroky, na které ukazuje jeho záznam ze dne (od nejstaršího; kroky jiných členů firmy tu nejsou, stejně jako odchozí zprávy bez návrhu).
     * Den, kdy nic nebylo, je prázdný detail. Datum, které v kalendáři neexistuje, je 404.
     */
    public function show(string $company, string $date): DrawerDayDetailResource
    {
        try {
            $day = LocalDate::fromString($date);
        } catch (InvalidArgumentException) {
            throw new NotFoundHttpException;
        }

        return new DrawerDayDetailResource($this->days->detail($day, Actor::tradesman(strtolower($company), UserContext::active())));
    }
}
