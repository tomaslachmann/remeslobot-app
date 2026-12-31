<?php

use App\Domain\Rules\Activities\OptionalActivities;
use App\Domain\Scheduling\Activities\ScheduledActivities;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

/*
 * Co běží samo, jde vypnout dohodou, nebo je tu napsané proč ne (#2540, ADR 0051: systémová je činnost, jejíž vypnutí by
 * ztratilo data nebo porušilo slib zákazníkovi, lhůtu, bezpečnost, právo nebo smlouvu s námi). Nový plánovaný příkaz ani
 * nová pravidelná činnost tak nevznikne bez rozhodnutí.
 */

/** Plánované příkazy z `routes/console.php` i service providerů, které dohoda nevypíná, a proč. */
const SYSTEM_COMMANDS = [
    'holidays:check-coverage' => 'provoz: hlídá data svátků, řemeslník ho nevidí',
    'companies:recheck-register' => 'registr: údaje firmy pro doklady',
    'proposals:follow-up' => 'životní cyklus karty: nabídka zrušení po 24 hodinách; připomenutí po dvou hodinách nic neposílá',
    'outbound:dispatch' => 'fronta zpráv: slib zákazníkovi',
    'rooms:stale-quarantine' => 'karanténa: zpráva zákazníka by se ztratila',
    'appointments:timers' => 'lhůty termínů: slib zákazníkovi; uvolnění nepotvrzeného termínu se bude ptát u svého spouštěče (#2540)',
    'push:next-stop' => 'aplikace ji zatím neumí zobrazit (#328, #495); volitelná bude, až to bude umět',
    'notebook:reminders' => 'řemeslník si o připomínku řekl',
    'activities:run-due' => 'společný spouštěč pravidelných činností; vypíná se každá zvlášť',
    'assistant:cues' => 'společný spouštěč myšlení; vypíná se u spouštěče konkrétní věci',
    'files:recover' => 'obnova souborů po výpadku',
    'files:clean-temporary' => 'úklid souborů',
    'exports:clean' => 'právo: smazání archivů po platnosti',
    'erasures:copy' => 'právo: záznamy o výmazu',
    'accounts:erase' => 'právo: výmaz účtu po lhůtě',
    'ai:fetch-usd-rate' => 'provoz: kurz pro počítání útraty',
    'companies:reduced-mode-return' => 'úsporný režim: konec omezení',
    'companies:trial-end' => 'smlouva s námi: konec zkušební doby',
    'subscriptions:unpaid' => 'smlouva s námi: nezaplacené předplatné',
    'model:prune' => 'právo: retence technických záznamů',
    'sign-in:prune' => 'bezpečnost: retence přihlašovacích kódů',
];

/** Pravidelné činnosti, které jednou dohodou vypnout nejde, a proč. */
const SYSTEM_ACTIVITIES = [
    'briefing' => 'večerní porada je záchytná síť a vypnout nejde; ranní se vypne ve společném modulu (#2540)',
];

/** Jméno příkazu bez cesty k PHP a argumentů; naplánovaná closure se pozná podle svého `name()`. */
function scheduledName(Event $event): string
{
    return $event instanceof CallbackEvent ? $event->getSummaryForDisplay()
        : (string) preg_replace("/^.*artisan['\"]? (\S+).*$/s", '$1', (string) $event->command);
}

it('každý plánovaný příkaz má napsané, proč ho dohoda nevypíná', function () {
    $planned = array_values(array_unique(array_map(scheduledName(...), app(Schedule::class)->events())));

    expect($planned)->toEqualCanonicalizing(array_keys(SYSTEM_COMMANDS));
});

it('každá pravidelná činnost jde vypnout dohodou, nebo má napsané proč ne', function () {
    $scheduled = app(ScheduledActivities::class)->names();

    expect($scheduled)->toContain('learned_week')
        ->and(array_values(array_diff($scheduled, app(OptionalActivities::class)->names())))->toEqualCanonicalizing(array_keys(SYSTEM_ACTIVITIES));
});
