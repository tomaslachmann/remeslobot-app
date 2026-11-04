<?php

namespace App\Domain\Events;

use App\Domain\Events\Internal\Blocked\BlockedCompanies;
use App\Domain\Events\Internal\Blocked\BlockedReplay;
use App\Domain\Events\Internal\ConsumerFailed;
use App\Domain\Events\Internal\Cursor;
use App\Domain\Events\Internal\Position;
use App\Support\Registry\UniqueNames;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * Pouští konzumenty nad logem událostí (outbox, ADR 0035, 0038). Každý má vlastní kurzor
 * a čte jen události, které už nemůže předběhnout žádná rozpracovaná transakce ({@see Cursor}).
 *
 * Každá událost je jedna transakce v kontextu své firmy: zámek konzumenta na začátku,
 * zpracování a posun kurzoru na konci se commitnou spolu, takže po restartu konzument
 * pokračuje od kurzoru a nic nezpracuje dvakrát. Po prvním selhání se odloží jen firma;
 * ostatní firmy pokračují a odložená firma později dohání svůj log ve stejném pořadí.
 */
final class EventConsumers
{
    /** @var array<string, Consumer> */
    private array $consumers;

    /**
     * @param  iterable<Consumer>  $consumers
     */
    public function __construct(iterable $consumers, private readonly EventLog $log)
    {
        $this->consumers = UniqueNames::index($consumers, fn (Consumer $consumer) => $consumer->name(), 'Konzument');
    }

    /**
     * Každému konzumentovi předá nejvýš `$batch` nových a po jedné odložené události na firmu.
     *
     * @return int kolik pozic se posunulo (včetně odložených a přeskočených firem)
     */
    public function run(int $batch = 100): int
    {
        $processed = 0;

        foreach ($this->consumers as $consumer) {
            $processed += (new BlockedReplay($this->log))->run($consumer, $batch);
            $processed += $this->drain($consumer, $batch);
        }

        return $processed;
    }

    private function drain(Consumer $consumer, int $batch): int
    {
        $cursor = Cursor::due($consumer->name(), $consumer->startsAt());
        $processed = 0;

        if ($cursor === null) {
            return 0;
        }

        foreach (Cursor::pending($cursor, $batch) as $next) {
            try {
                $handled = $this->handle($consumer, $cursor, $next);
            } catch (Throwable $e) {
                if (! $this->failed($consumer, $cursor, $next, $e)) {
                    break;
                }
                $cursor = $next;
                $processed++;

                continue;
            }

            // Konzumenta právě pouští jiný worker, nebo už kurzor posunul: další běh načte od nového místa.
            if (! $handled) {
                break;
            }

            $cursor = $next;
            $processed++;
        }

        return $processed;
    }

    /** Záznam chyby se uloží zvlášť; odložení firmy a posun kurzoru jsou atomické. */
    private function failed(Consumer $consumer, Position $from, Position $at, Throwable $e): bool
    {
        $company = $at->companyId ?? throw new LogicException('Událost nemá firmu.');
        try {
            $failures = CompanyContext::run($company, function () use ($consumer, $from, $at): int {
                if (! Cursor::claim($consumer->name(), $from)) {
                    return 0;
                }

                return Cursor::fail($consumer->name(), $at);
            });
            if ($failures === 0) {
                return false;
            }
            if ($failures === 1) {
                report(ConsumerFailed::at($consumer->name(), $at, $e));
            }

            return CompanyContext::run($company, function () use ($consumer, $from, $at): bool {
                if (! Cursor::claim($consumer->name(), $from)) {
                    return false;
                }
                BlockedCompanies::block($consumer->name(), $from, $at);
                Cursor::advance($consumer->name(), $from, $at)
                    ?: throw new \RuntimeException('Odložený kurzor nelze posunout.');

                return true;
            });
        } catch (Throwable $notRecorded) {
            if (! isset($failures) || $failures === 1) {
                report($notRecorded);
            }
            if (! isset($failures)) {
                report(ConsumerFailed::at($consumer->name(), $at, $e));
            }

            return false;
        }
    }

    /**
     * Provozní seznam bez obsahu události.
     *
     * @return list<\stdClass>
     */
    public function blocked(int $limit = 100, int $offset = 0): array
    {
        return BlockedCompanies::positions(null, false, $limit, $offset);
    }

    /**
     * Konzumenti odložení pro firmu aktuálního kontextu (pod RLS jen její bloky), bez ohledu na
     * to, kolik bloků mají jiné firmy. Bez kontextu firmy prázdné.
     *
     * @return list<string> jména konzumentů
     */
    public function blockedInCurrentCompany(): array
    {
        return array_values(array_filter(array_keys($this->consumers), fn (string $name) => BlockedCompanies::find($name) !== null));
    }

    /** Operátor v bezpečném provozním prostředí naplánuje okamžité opakování. */
    public function retry(string $consumer, string $company): bool
    {
        if (! isset($this->consumers[$consumer]) || ! Str::isUuid($company)) {
            return false;
        }

        if (CompanyContext::run($company, fn () => BlockedCompanies::find($consumer)) === null) {
            return false;
        }

        return BlockedCompanies::retry($company, $consumer);
    }

    private function handle(Consumer $consumer, Position $from, Position $to): bool
    {
        $companyId = $to->companyId ?? throw new LogicException("Událost {$to->seq} nemá firmu.");

        return CompanyContext::run($companyId, function () use ($consumer, $from, $to): bool {
            if (! Cursor::claim($consumer->name(), $from)) {
                return false;
            }

            if (BlockedCompanies::find($consumer->name()) === null) {
                $consumer->handle($this->log->find($to->seq));
            }

            // Pod zámkem konzumenta kurzor nikdo jiný neposune; kdyby přesto, vrátí se i zpracování.
            Cursor::advance($consumer->name(), $from, $to)
                ?: throw new LogicException("Kurzor konzumenta {$consumer->name()} posunul během zpracování někdo jiný.");

            return true;
        });
    }
}
