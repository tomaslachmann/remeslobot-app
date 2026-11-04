<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;
use LogicException;
use PDO;
use Pdo\Pgsql;

/**
 * Čekání na práci v PostgreSQL přes `LISTEN/NOTIFY` místo pevného spánku (#357). Upozornění
 * posílá databáze po commitu zápisu (trigger `notify_insert`: log událostí, fronta úloh), proces
 * čeká nejvýš `$seconds` a pak se podívá sám. Polling tak zůstává pojistkou: upozornění ztracené
 * pádem spojení nebo poslané dřív, než proces začal poslouchat, práci zdrží nejvýš o tuto dobu.
 *
 * Poslouchá na výchozím spojení procesu, druhé trvalé spojení nepotřebuje. `LISTEN` posílá
 * před každým čekáním, nespoléhá na paměť procesu: dotaz zároveň ověří spojení, Laravel po jeho
 * ztrátě připojí nové a to začne poslouchat znovu. `LISTEN` patří k sezení, potřebuje tedy přímé
 * spojení do Postgresu (nebo pooler v režimu session); pooler v režimu transakcí aplikace kvůli
 * proměnným sezení pro RLS stejně nesmí (ADR 0011 v `docs/fable/adr-navrhy`).
 */
final class Wakeup
{
    /**
     * Počká na upozornění v kanálu `$channel`, nejvýš `$seconds` sekund. Vrátí `true`, když
     * proces probudilo upozornění v tomto kanálu, jinak `false`. Upozornění jiných kanálů, které
     * spojení poslouchá, čekání neukončí a s probuzením se zahodí (proces v provozu čeká jen na
     * jednom kanálu). Dřív bez upozornění skončí po signálu (worker má hned skončit) nebo na
     * mrtvém spojení; další čekání začne dotazem, po kterém Laravel připojí nové spojení, takže
     * z toho smyčka bez čekání nevznikne. Ani spojení, které poslouchat neumí, smyčku nezpůsobí:
     * i po `LISTEN` se čeká celou dobu.
     */
    public static function wait(string $channel, float $seconds): bool
    {
        if ($seconds <= 0) {
            return false;
        }
        $connection = DB::connection();
        if ($connection->transactionLevel() !== 0) {
            throw new LogicException('Na probuzení se čeká mimo transakci: upozornění chodí jen mezi transakcemi.');
        }

        // Upozornění z doby před prvním LISTEN proces neuvidí; práci, kterou ohlásilo, dožene pojistka.
        // Na kanálu, který sezení už poslouchá, LISTEN nic nedělá.
        // LISTEN jde bez připraveného dotazu (PDO::exec): jeden dotaz bez prepare a DEALLOCATE, stejné
        // chování na každé verzi libpq (pdo_pgsql s libpq < 17 připravený dotaz uvolňuje dalším dotazem
        // DEALLOCATE). Poslední dotaz sezení před čekáním je tak vždy LISTEN; podle něj testy
        // v pg_stat_activity poznají, že proces čeká. Parametry LISTEN nebere: kanál jde do dotazu jako
        // identifikátor v uvozovkách se zdvojenými uvozovkami uvnitř.
        // @phpstan-ignore argument.type
        $connection->unprepared('listen "'.str_replace('"', '""', $channel).'"');
        $pdo = $connection->getPdo();
        if (! $pdo instanceof Pgsql) {
            throw new LogicException('Probuzení umí jen spojení PostgreSQL.');
        }

        // Monotónní čas (nanosekundy): posun hodin systému termín neposune.
        $deadline = hrtime(true) + (int) ($seconds * 1e9);
        while (($left = $deadline - hrtime(true)) > 0) {
            $notification = $pdo->getNotify(PDO::FETCH_ASSOC, (int) ceil($left / 1e6));
            if ($notification === false) {
                return false;
            }
            if ($notification['message'] === $channel) {
                // Upozornění, která přišla mezitím, nic nového neřeknou: proces se podívá jednou za všechna.
                while ($pdo->getNotify() !== false);

                return true;
            }
            // Upozornění jiného kanálu, který spojení také poslouchá, proces nebudí: čeká dál.
        }

        return false;
    }
}
