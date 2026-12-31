<?php

use App\Domain\Rules\Activities\OptionalActivity;
use App\Domain\Scheduling\Activities\ScheduledActivity;
use Tests\Support\Arch\PhpFiles;

/*
 * Co běží samo, jde vypnout dohodou, nebo je tu napsané proč ne (#2540, ADR 0051: systémová je činnost, jejíž vypnutí by
 * ztratilo data nebo porušilo slib zákazníkovi, lhůtu, bezpečnost, právo nebo smlouvu s námi). Nový plánovaný příkaz ani
 * nová pravidelná činnost tak nevznikne bez rozhodnutí.
 */

/** Plánované příkazy z `routes/console.php`, které dohoda nevypíná, a proč. */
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
    'sign-in:prune' => 'bezpečnost: retence přihlašovacích kódů',
];

/** Pravidelné činnosti, které jednou dohodou vypnout nejde, a proč. */
const SYSTEM_ACTIVITIES = [
    'briefing' => 'večerní porada je záchytná síť a vypnout nejde; ranní se vypne ve společném modulu (#2540)',
];

/**
 * Jména modulů rozhraní `$interface` z kódu; architektonický test aplikaci nespouští.
 *
 * @param  class-string<ScheduledActivity|OptionalActivity>  $interface
 * @return list<string>
 */
function activityNames(string $interface): array
{
    $names = [];
    foreach (PhpFiles::classesUnder('app/Domain') as $class) {
        if (is_subclass_of($class, $interface) && (new ReflectionClass($class))->isInstantiable()) {
            $names[] = (new ReflectionClass($class))->newInstanceWithoutConstructor()->name();
        }
    }

    return $names;
}

test('každý plánovaný příkaz má napsané, proč ho dohoda nevypíná', function () {
    $code = (string) file_get_contents(__DIR__.'/../../routes/console.php');
    preg_match_all("/Schedule::command\\('([^' ]+)/", $code, $found);

    expect($found[1])->toEqualCanonicalizing(array_keys(SYSTEM_COMMANDS))
        // Nic se neplánuje jinak než příkazem se jménem, jinak by ho výčet neviděl.
        ->and(substr_count($code, 'Schedule::'))->toBe(count($found[1]));
});

test('každá pravidelná činnost jde vypnout dohodou, nebo má napsané proč ne', function () {
    $scheduled = activityNames(ScheduledActivity::class);

    expect($scheduled)->toContain('learned_week')
        ->and(array_values(array_diff($scheduled, activityNames(OptionalActivity::class))))->toEqualCanonicalizing(array_keys(SYSTEM_ACTIVITIES));
});
