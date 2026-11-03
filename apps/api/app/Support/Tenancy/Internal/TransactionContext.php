<?php

namespace App\Support\Tenancy\Internal;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/** Transakční nastavení identity a jeho stav v procesu na jednotlivých spojeních. */
final class TransactionContext
{
    private ?string $current = null;

    /** @var array<string, string|null> */
    private array $applied = [];

    public function __construct(private readonly string $setting, private readonly string $label) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @param-immediately-invoked-callable $callback
     */
    public function actingFor(string $id, Closure $callback): mixed
    {
        if (! Str::isUuid($id)) {
            throw new InvalidArgumentException("Neplatné ID {$this->label} {$id}.");
        }
        $id = strtolower($id);
        if ($this->current !== null && $this->current !== $id) {
            throw new LogicException("Kontext {$this->label} již patří {$this->current}, na {$id} přepnout nejde.");
        }
        $previous = $this->current;
        $this->current = $id;
        try {
            return $callback();
        } finally {
            $this->current = $previous;
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @param-immediately-invoked-callable $callback
     */
    public function run(string $id, Closure $callback, ?string $connection = null): mixed
    {
        $connection ??= DB::getDefaultConnection();

        return DB::connection($connection)->transaction(fn () => $this->actingFor($id, function () use ($connection, $callback) {
            $previous = $this->applied[$connection] ?? null;
            try {
                $this->apply($connection, $this->current);
                $result = $callback();
                $this->apply($connection, $previous);

                return $result;
            } finally {
                // Při SQL chybě nastavení vrátí rollback, procesní stav musíme vrátit vždy.
                $this->applied[$connection] = $previous;
            }
        }));
    }

    public function current(): ?string
    {
        return $this->current;
    }

    public function active(?string $connection = null): ?string
    {
        return $this->applied[$connection ?? DB::getDefaultConnection()] ?? null;
    }

    private function apply(string $connection, ?string $id): void
    {
        DB::connection($connection)->select('select set_config(?, ?, true)', [$this->setting, $id ?? '']);
        $this->applied[$connection] = $id;
    }
}
