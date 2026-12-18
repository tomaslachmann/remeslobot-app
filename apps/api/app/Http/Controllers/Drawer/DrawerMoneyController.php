<?php

namespace App\Http\Controllers\Drawer;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Drawer\Sections\Money\Money;
use App\Http\Controllers\Controller;
use App\Http\Resources\Drawer\DrawerMoneyResource;
use App\Support\Tenancy\UserContext;

/** Přihrádka Peníze (#293): souhrn měsíce, kdo dluží a naposledy zaplaceno, jen ke čtení. */
final class DrawerMoneyController extends Controller
{
    /**
     * Souhrn měsíce, kdo dluží a naposledy zaplaceno.
     *
     * Finance vidí jen vlastník firmy, ostatním je odmítnutí `records_owner_only` jako u výpisu faktur.
     *
     * Peníze počítá server ze stavu úhrady a zapečetěných částek; aplikace je jen ukáže. Částky jsou v haléřích
     * s DPH a v měně `month.currency` (doklady i platby jsou jen v CZK). `month` je kalendářní měsíc dneška firmy
     * (`from` až `to` včetně). `invoiced`, `waiting` a `overdue` jsou po fakturách vystavených v tom měsíci: `invoiced`
     * jejich částky k úhradě, `waiting` zbytek těch k úhradě a `overdue` zbytek těch po splatnosti; co ubral dobropis,
     * v nich není. `invoices_count` je počet těch faktur. `paid` jsou peníze, které v tom měsíci přišly: platné platby
     * (stornované ne) s dnem platby v měsíci, ať šly na fakturu z kteréhokoli měsíce. `costs` jsou náklady s nákupem
     * v tomtéž měsíci v CZK (bez nákladů s nejasnou částkou), `count` kolik se jich sečetlo. `debtors` jsou všechny
     * otevřené faktury (k úhradě nebo po splatnosti, i z dřívějších měsíců), napřed po splatnosti, pak k úhradě, v obou
     * od nejdřívější splatnosti; `days_overdue` je `null` u faktury ve splatnosti, `reminders_sent` kolik připomínek
     * zákazníkovi odešlo nebo mohlo odejít (i odesílané a s neznámým stavem, stažené ne) a `last_reminder_on` den té
     * poslední v čase firmy. `recent_payments` je nejvýš pět posledních platných plateb od nejnovějšího dne platby
     * s doklady, na které šly, a se zdrojem (`source`); další čte výpis druhu `payments`.
     * Adresy (`invoices/…`, `people/…`, `payments/…`) jdou přečíst celé záznamy šuplíku.
     *
     * @throws Rejection
     */
    public function show(Money $money, string $company): DrawerMoneyResource
    {
        return new DrawerMoneyResource($money->overview(Actor::tradesman(strtolower($company), UserContext::active())));
    }
}
