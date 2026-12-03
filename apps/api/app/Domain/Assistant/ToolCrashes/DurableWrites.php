<?php

namespace App\Domain\Assistant\ToolCrashes;

use App\Support\Tenancy\Connections;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Event;

/**
 * Kolik zápisů procesu už je v databázi trvale (#1713, review B1): {@see ToolCrash} podle něj pozná, jestli spadlé
 * volání nástroje něco uložilo. Jedno obecné místo pro všechny nástroje a rozhodnutí brány, bez výčtu nástrojů.
 *
 * Zápis je každý příkaz databáze kromě `select` (čtení, i `set_config` kontextu firmy). Trvalý je, když proběhl mimo
 * transakci (autocommit: fronta, zámky a cache v databázi), nebo když transakci, ve které proběhl, commit uzavřel až
 * na úroveň 0. Rollback na úroveň 0 rozpracované zápisy spojení zahodí; zápis ve vnořené transakci (savepoint), kterou
 * vrátil rollback, se počítá dál, dokud se nevrátí i vnější: chyba je tu jen na opatrnou stranu (výjimka pak propadne
 * jobu jako před #1713). Technické logy na spojení {@see Connections::LOG} (záznamy volání modelu, paměť nástrojů,
 * kroky tahu) se nepočítají: zapisují se mimo transakci volajícího a idempotence nástroje je nedopisuje.
 *
 * Testy v `tests/Feature` běží v transakci (`RefreshDatabaseAsOwner`), takže tam detektor trvalý zápis nevidí; testy
 * chování pádů nástrojů patří do `tests/Integration` (`CleanDatabase`).
 */
#[Singleton]
final class DurableWrites
{
    private int $durable = 0;

    /** @var array<string, true> spojení s rozpracovaným zápisem v otevřené transakci */
    private array $pending = [];

    public function __construct()
    {
        Event::listen(QueryExecuted::class, $this->executed(...));
        Event::listen(TransactionCommitted::class, fn (TransactionCommitted $e) => $this->ended($e->connection, durable: true));
        Event::listen(TransactionRolledBack::class, fn (TransactionRolledBack $e) => $this->ended($e->connection, durable: false));
    }

    /** Počet trvalých zápisů od startu procesu; porovnává se před voláním a po něm. */
    public function count(): int
    {
        return $this->durable;
    }

    private function executed(QueryExecuted $query): void
    {
        if ($query->connectionName === Connections::LOG || preg_match('/^\s*select\b/i', $query->sql) === 1) {
            return;
        }
        if ($query->connection->transactionLevel() === 0) {
            $this->durable++;
        } else {
            $this->pending[(string) $query->connectionName] = true;
        }
    }

    private function ended(Connection $connection, bool $durable): void
    {
        $name = (string) $connection->getName();
        if ($connection->transactionLevel() > 0 || ! isset($this->pending[$name])) {
            return;
        }
        unset($this->pending[$name]);
        if ($durable) {
            $this->durable++;
        }
    }
}
