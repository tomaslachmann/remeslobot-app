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
     * a v měně `month.currency` (doklady i platby jsou jen v CZK). `month` jsou faktury vystavené v kalendářním
     * měsíci dneška firmy (`from` až `to` včetně): `invoiced` jejich částky k úhradě, `paid` platné
     * platby na ně (stornované ne), `waiting` zbytek těch k úhradě a `overdue` zbytek těch po splatnosti;
     * co ubral dobropis, není v žádném z posledních tří. `costs` jsou náklady s nákupem v tomtéž měsíci v CZK
     * (bez nákladů s nejasnou částkou), `count` kolik se jich sečetlo. `debtors` jsou všechny otevřené faktury
     * (k úhradě nebo po splatnosti, i z dřívějších měsíců), napřed po splatnosti, pak k úhradě, v obou od
     * nejdřívější splatnosti; `days_overdue` je `null` u faktury ve splatnosti, `reminders_sent` kolik připomínek
     * zákazníkovi odešlo a `last_reminder_on` den té poslední v čase firmy. `recent_payments` je nejvýš pět
     * posledních platných plateb od nejnovějšího dne platby s doklady, na které šly; další čte výpis druhu `payments`.
     * Adresy (`invoices/…`, `people/…`, `payments/…`) jdou přečíst celé záznamy šuplíku.
     *
     * @throws Rejection
     */
    public function show(Money $money, string $company): DrawerMoneyResource
    {
        return new DrawerMoneyResource($money->overview(Actor::tradesman(strtolower($company), UserContext::active())));
    }
}
