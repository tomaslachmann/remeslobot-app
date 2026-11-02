<?php

namespace App\Domain\Events;

use App\Domain\Events\Internal\ConsumerFailed;
use App\Domain\Events\Internal\Cursor;
use App\Domain\Events\Internal\Position;
use App\Support\Tenancy\CompanyContext;
use LogicException;
use Throwable;

/**
 * Pouští konzumenty nad logem událostí (outbox, ADR 0035, 0038). Každý má vlastní kurzor
 * a čte jen události, které už nemůže předběhnout žádná rozpracovaná transakce ({@see Cursor}).
 *
 * Každá událost je jedna transakce v kontextu své firmy: posun kurzoru a zpracování se
 * commitnou spolu, takže po restartu konzument pokračuje od kurzoru a nic nezpracuje dvakrát.
 * Když konzument selže, chyba se nahlásí, kurzor zůstane před událostí a konzument
 * do dalšího běhu stojí; ostatní běží dál.
 */
final class EventConsumers
{
    /** @var list<Consumer> */
    private array $consumers = [];

    /**
     * @param  iterable<Consumer>  $consumers
     */
    public function __construct(iterable $consumers, private readonly EventLog $log)
    {
        $names = [];

        foreach ($consumers as $consumer) {
            if (isset($names[$consumer->name()])) {
                throw new LogicException("Konzument {$consumer->name()} je registrovaný dvakrát.");
            }

            $names[$consumer->name()] = true;
            $this->consumers[] = $consumer;
        }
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
        $cursor = Cursor::of($consumer->name());
        $processed = 0;

        foreach (Cursor::pending($cursor, $batch) as $next) {
            try {
                $handled = $this->handle($consumer, $cursor, $next);
            } catch (Throwable $e) {
                report(ConsumerFailed::at($consumer->name(), $next, $e));

                break;
            }

            // Kurzor mezitím posunul jiný worker: další dávka se načte od nového místa.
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
            if (! Cursor::advance($consumer->name(), $from, $to)) {
                return false;
            }

            $consumer->handle($this->log->find($to->seq));

            return true;
        });
    }
}
