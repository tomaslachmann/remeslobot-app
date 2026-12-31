<?php

use App\Domain\Exports\Archive\ArchiveStore;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Notebook\Reminders\SendReminders;
use App\Domain\People\ErasureLedger\ErasureLedgerCopy;
use App\Domain\People\ErasureLedger\RepeatErasures;
use App\Domain\Push\NextStop\SyncNextStops;
use App\Domain\Users\Erasure\AccountErasure;
use App\Support\Logging\ThrottledAlert;
use App\Support\Time\DatabaseHolidayCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
 * Svátky jsou v tabulce zmražené po rocích (ADR 0038). Rok bez svátků je chyba až
 * v provozu, takže chybějící roky je potřeba přidat migrací s předstihem.
 */
Artisan::command('holidays:check-coverage', function (DatabaseHolidayCalendar $calendar): int {
    /** @var Command $this */
    $year = CarbonImmutable::now()->year;
    $missing = array_values(array_filter(range($year, $year + 2), fn (int $y) => ! $calendar->covers($y)));

    if ($missing !== []) {
        report(new RuntimeException('Tabulka holidays nepokrývá roky '.implode(', ', $missing).'. Přidej migraci se svátky.'));
        $this->error('Chybí svátky pro roky '.implode(', ', $missing).'.');

        return Command::FAILURE;
    }

    $this->info('Svátky pokrývají roky '.$year.'–'.($year + 2).'.');

    return Command::SUCCESS;
})->purpose('Nahlásí, když tabulka svátků nepokrývá letošek a dva další roky');

Schedule::command('holidays:check-coverage')->daily();

// Nová živnost se znovu dohledá v registru a nabídne převzetí údajů kartou (#209); jednou denně stačí, registr
// nový subjekt zapisuje v řádu dnů. Čas je mimo špičku a mimo celou hodinu.
Schedule::command('companies:recheck-register')->dailyAt('03:40')->onOneServer()->withoutOverlapping(10);

// Připomenutí otázek a nabídky zrušení schválení bez odpovědi (datový model §9.3).
Schedule::command('proposals:follow-up')->everyMinute()->withoutOverlapping(5);

// Odchozí zprávy zákazníkům: po oknu na vrácení a tichých hodinách, dohledání `unknown` (#36).
Schedule::command('outbound:dispatch')->everyMinute()->withoutOverlapping(5);

// Zpráva, která na karanténu čeká déle než její lhůta, se uloží jako nepřečtená a dostane tah (#1758).
Schedule::command('rooms:stale-quarantine')->everyMinute()->withoutOverlapping(5);

// Lhůty a připomínky termínů (#27, datový model §9.1).
Schedule::command('appointments:timers')->everyMinute()->withoutOverlapping(5);

// Další zastávka na zamčené obrazovce (#495): konec termínu, přesun, nový den i obnova živé aktivity.
Artisan::command('push:next-stop', fn (SyncNextStops $stops) => $stops->run())->purpose('Pošle telefonům členů jejich další zastávku, když se změnila');
Schedule::command('push:next-stop')->everyMinute()->onOneServer()->withoutOverlapping(5);

// Připomínky Zápisníku v čas (#300): oznámení řemeslníkovi a push, bez volání modelu.
Artisan::command('notebook:reminders {--limit=500 : Kolik záznamů nejvýš zpracovat}', function (SendReminders $reminders): int {
    /** @var Command $this */
    ['sent' => $sent, 'due' => $due] = $reminders->run((int) $this->option('limit'));
    $this->info("Připomínky Zápisníku: {$sent} z {$due}.");

    return Command::SUCCESS;
})->purpose('Pošle řemeslníkovi připomínky ze Zápisníku, na které přišla řada');
Schedule::command('notebook:reminders')->everyMinute()->withoutOverlapping(5);

// Pravidelné činnosti, na které přišel čas: porady, týdenní shrnutí, měsíční balík (#2533).
Schedule::command('activities:run-due')->everyMinute()->onOneServer()->withoutOverlapping(5);

Schedule::command('assistant:cues')->everyMinute()->onOneServer()->withoutOverlapping(5);

// Obnova výpadků disku a procesu (#146).
Schedule::command('files:recover')->everyFiveMinutes()->withoutOverlapping(5);

// Samostatný denní průchod disku nezdržuje obnovu objektů každých pět minut.
Artisan::command('files:clean-temporary', function (ObjectStore $store): int {
    $store->cleanupTemporaryFiles(now()->subDay()->getTimestamp());

    return Command::SUCCESS;
});
Schedule::command('files:clean-temporary')->daily()->onOneServer()->withoutOverlapping(10);

// Archivy exportů po 24 hodinách (#71, ADR 0040).
Artisan::command('exports:clean', function (ArchiveStore $store): int {
    $store->clean(now());

    return Command::SUCCESS;
})->purpose('Smaže archivy exportů, kterým skončila platnost');
Schedule::command('exports:clean')->everyFifteenMinutes()->onOneServer()->withoutOverlapping(10);

// Záznamy o výmazu mimo databázi, aby výmaz přežil její obnovu ze zálohy (#297, ADR 0040).
// Zároveň pozná, že po obnově nikdo nepustil `erasures:repeat`: skončí chybou a ohlásí to, sám nic nemaže.
Artisan::command('erasures:copy', function (ErasureLedgerCopy $copy, RepeatErasures $erasures): int {
    /** @var Command $this */
    $this->info("Nově zkopírované záznamy o výmazu: {$copy->sync()}.");
    $waiting = array_filter(['person_ids' => $erasures->waiting(), 'account_ids' => $erasures->waitingAccounts()]);
    if ($waiting === []) {
        return Command::SUCCESS;
    }
    $message = 'Databáze zase drží údaje vymazaných lidí a účtů ('.array_sum(array_map(count(...), $waiting)).'). Pusť erasures:repeat.';
    ThrottledAlert::critical('erasures-waiting-alert', 3600, $message, $waiting);
    $this->error($message);

    return Command::FAILURE;
})->purpose('Doplní kopii záznamů o výmazu mimo databázi');
Schedule::command('erasures:copy')->everyMinute()->onOneServer()->withoutOverlapping(5);

// Jen ručně po obnově databáze, před spuštěním workerů a plánovače (README, Obnova ze zálohy a výmazy).
Artisan::command('erasures:repeat', function (RepeatErasures $erasures): int {
    /** @var Command $this */
    ['repeated' => $repeated, 'failed' => $failed] = $erasures->run();
    $this->info("Zopakované výmazy: {$repeated}, selhalo: {$failed}.");

    return $failed === 0 ? Command::SUCCESS : Command::FAILURE;
})->purpose('Zopakuje výmazy lidí a účtů, které obnova ze zálohy vrátila');

// Účty po ochranné lhůtě (#1627, ADR 0040). Co se nepovede, zkusí další běh a provoz dostane upozornění.
Artisan::command('accounts:erase', function (AccountErasure $erasure): int {
    /** @var Command $this */
    ['erased' => $erased, 'failed' => $failed] = $erasure->run();
    $this->info("Smazané účty: {$erased}, selhalo: {$failed}.");

    return $failed === 0 ? Command::SUCCESS : Command::FAILURE;
})->purpose('Smaže účty, kterým skončila ochranná lhůta, i s jejich firmami a soubory');
Schedule::command('accounts:erase')->everyFiveMinutes()->onOneServer()->withoutOverlapping(10);

// Retence kódů z SMS a nonce pro přihlášení (#13, ADR 0040).
Schedule::command('sign-in:prune')->hourly()->withoutOverlapping(5);
