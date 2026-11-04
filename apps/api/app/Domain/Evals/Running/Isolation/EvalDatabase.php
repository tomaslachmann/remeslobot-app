<?php

namespace App\Domain\Evals\Running\Isolation;

use App\Support\Tenancy\Connections;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use PDOException;

/**
 * Eval sada běží jen nad vlastní databází (`ai.evals.database`, výchozí `remeslobot_evals`)
 * a nikdy v produkci. Firmy běhů v ní zůstávají (nemažou se) a nad ní neběží scheduler,
 * workery ani konzumenti událostí běžné aplikace.
 *
 * Ověřuje skutečnou databázi spojení, kterými běh zapisuje (`current_database()`), takže
 * pojistku neobejde ani `DB_URL` v `.env`. `EVALS_DATABASE` nikdy nesmí mířit na vývojovou ani
 * produkční databázi: pojistka by prošla a nad tou databází běží workery a scheduler.
 */
final readonly class EvalDatabase
{
    /** Spojení, kterými eval zapisuje: data firem běhů a záznam volání modelu. */
    private const array CONNECTIONS = [Connections::APP, Connections::LOG];

    public function __construct(private Application $app) {}

    /** Proč eval tady běžet nesmí; `null` = smí. */
    public function refusal(): ?string
    {
        if ($this->app->isProduction()) {
            return 'Eval sada v produkci neběží.';
        }
        $expected = Config::string('ai.evals.database');

        foreach (self::CONNECTIONS as $connection) {
            try {
                $actual = DB::connection($connection)->scalar('select current_database()');
            } catch (PDOException $e) {
                // I `QueryException`; po pokusu o nové spojení vyletí i holá `PDOException`.
                return sprintf(
                    'Spojení %s se k databázi nepřipojí (%s). Když chybí databáze evalu %s (svazek Postgresu z doby před eval sadou), založ ji jednou ručně podle apps/api/evals/README.md (Kde eval běží).',
                    $connection, ($e->getPrevious() ?? $e)->getMessage(), $expected,
                );
            }

            if ($actual !== $expected) {
                return sprintf(
                    'Eval sada běží jen nad vlastní databází %s (ai.evals.database), spojení %s míří na %s. Návod: apps/api/evals/README.md.',
                    $expected, $connection, is_string($actual) ? $actual : '?',
                );
            }
        }

        return null;
    }
}
