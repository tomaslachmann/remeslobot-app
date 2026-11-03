<?php

namespace App\Domain\Events;

use App\Domain\Events\Internal\Blocked\BlockedCompanies;
use App\Domain\Events\Internal\Blocked\BlockedReplay;
use App\Domain\Events\Internal\Blocked\ConsumerBlocked;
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
 * pokračuje od kurzoru a nic nezpracuje dvakrát. Po třech selháních se odstaví jen firma;
 * ostatní firmy pokračují a odložená firma později dohání svůj log ve stejném pořadí.
 */
final class EventConsumers
{
    private const int FAILURES_BEFORE_BLOCK = 3;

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

    /** Po třetím selhání atomicky odloží jen firmu a posune globální kurzor. */
    private function failed(Consumer $consumer, Position $from, Position $at, Throwable $e): bool
    {
        $company = $at->companyId ?? throw new LogicException('Událost nemá firmu.');
        try {
            [$first, $blocked] = CompanyContext::run($company, function () use ($consumer, $from, $at, $company): array {
                if (! Cursor::claim($consumer->name(), $from)) {
                    return [false, false];
                }
                $failures = Cursor::fail($consumer->name(), $at);
                if ($failures < self::FAILURES_BEFORE_BLOCK) {
                    return [$failures === 1, false];
                }
                BlockedCompanies::block($company, $consumer->name(), $from, $at, $failures);
                Cursor::advance($consumer->name(), $from, $at)
                    ?: throw new LogicException('Odložený kurzor nelze posunout.');

                return [false, true];
            });
        } catch (Throwable $notRecorded) {
            report($notRecorded);
            report(ConsumerFailed::at($consumer->name(), $at, $e));

            return false;
        }
        if ($first) {
            report(ConsumerFailed::at($consumer->name(), $at, $e));
        }
        if ($blocked) {
            report(new ConsumerBlocked($consumer->name(), $company, $at->seq));
        }

        return $blocked;
    }

    /** Provozní seznam: jen identifikátory a stav, bez obsahu události. */
    /** @return list<\stdClass> */
    public function blocked(int $limit = 100, int $offset = 0): array
    {
        return BlockedCompanies::positions(null, false, $limit, $offset);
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
