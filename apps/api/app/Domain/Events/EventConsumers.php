<?php

namespace App\Domain\Events;

use App\Domain\Events\Internal\ConsumerFailed;
use App\Domain\Events\Internal\Cursor;
use App\Domain\Events\Internal\Position;
use App\Domain\Events\Internal\UniqueNames;
use App\Support\Tenancy\CompanyContext;
use LogicException;
use Throwable;

/**
 * Pouští konzumenty nad logem událostí (outbox, ADR 0035, 0038). Každý má vlastní kurzor
 * a čte jen události, které už nemůže předběhnout žádná rozpracovaná transakce ({@see Cursor}).
 *
 * Každá událost je jedna transakce v kontextu své firmy: zámek konzumenta na začátku,
 * zpracování a posun kurzoru na konci se commitnou spolu, takže po restartu konzument
 * pokračuje od kurzoru a nic nezpracuje dvakrát. Když konzument selže, kurzor zůstane před
 * událostí a další pokus se exponenciálně odloží; nahlásí se jen první selhání na té
 * události. Ostatní konzumenti běží dál.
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
     * Každému konzumentovi předá nejvýš `$batch` nových událostí.
     *
     * @return int kolik událostí se zpracovalo celkem
     */
    public function run(int $batch = 100): int
    {
        $processed = 0;

        foreach ($this->consumers as $consumer) {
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
                if (Cursor::fail($consumer->name(), $next) === 1) {
                    report(ConsumerFailed::at($consumer->name(), $next, $e));
                }

                break;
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

    private function handle(Consumer $consumer, Position $from, Position $to): bool
    {
        $companyId = $to->companyId ?? throw new LogicException("Událost {$to->seq} nemá firmu.");

        return CompanyContext::run($companyId, function () use ($consumer, $from, $to): bool {
            if (! Cursor::claim($consumer->name(), $from)) {
                return false;
            }

            $consumer->handle($this->log->find($to->seq));

            // Pod zámkem konzumenta kurzor nikdo jiný neposune; kdyby přesto, vrátí se i zpracování.
            Cursor::advance($consumer->name(), $from, $to)
                ?: throw new LogicException("Kurzor konzumenta {$consumer->name()} posunul během zpracování někdo jiný.");

            return true;
        });
    }
}
