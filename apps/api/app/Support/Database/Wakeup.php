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
 * Poslouchá na výchozím spojení procesu, druhé trvalé spojení nepotřebuje. Jestli spojení
 * poslouchá, se ptá databáze, ne paměť procesu: dotaz zároveň ověří spojení, Laravel po jeho
 * ztrátě připojí nové a to začne poslouchat znovu. `LISTEN` patří k sezení, potřebuje tedy přímé
 * spojení do Postgresu (nebo pooler v režimu session); pooler v režimu transakcí aplikace kvůli
 * proměnným sezení pro RLS stejně nesmí (ADR 0011 v `docs/fable/adr-navrhy`).
 */
final class Wakeup
{
    /**
     * Počká na upozornění v kanálu `$channel`, nejvýš `$seconds` sekund. Vrátí `true`, když
     * proces probudilo upozornění, jinak `false`. Dřív bez upozornění skončí po signálu (worker
     * má hned skončit) nebo na mrtvém spojení; další čekání začne dotazem, po kterém Laravel
     * připojí nové spojení, takže z toho smyčka bez čekání nevznikne. Ani spojení, které poslouchat
     * neumí, smyčku nezpůsobí: i po `LISTEN` se čeká celou dobu.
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

        if ($connection->scalar('select ? = any(array(select pg_listening_channels()))', [$channel]) !== true) {
            // Upozornění z doby před LISTEN proces neuvidí; práci, kterou ohlásilo, dožene pojistka.
            $connection->statement('listen "'.str_replace('"', '""', $channel).'"');
        }
        $pdo = $connection->getPdo();
        if (! $pdo instanceof Pgsql) {
            throw new LogicException('Probuzení umí jen spojení PostgreSQL.');
        }

        if ($pdo->getNotify(PDO::FETCH_ASSOC, (int) ceil($seconds * 1000)) === false) {
            return false;
        }
        // Upozornění, která přišla mezitím, nic nového neřeknou: proces se podívá jednou za všechna.
        while ($pdo->getNotify() !== false);

        return true;
    }
}
