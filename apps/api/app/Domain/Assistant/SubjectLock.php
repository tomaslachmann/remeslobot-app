<?php

namespace App\Domain\Assistant;

use App\Support\Queue\QueueWorkers;
use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use LogicException;

/**
 * Zámek subjektu tahu pro joby fronty `assistant` (souběh H4, #118): na jednom subjektu firmy
 * běží nejvýš jeden job tahu ({@see RunAssistantTurn}) nebo jeho ukončení
 * (úklid {@see RecoverAssistantTurn}), oba pod stejným klíčem. Zámek je vždy ve sdílené databázové
 * cache (`cache.lock_store`), ne ve výchozí podle `CACHE_STORE`: s `array`, `file` nebo lokálním
 * Redisem by dva workery vzaly tentýž tah zároveň.
 *
 * Job, který zámek nedostane, se vrátí do fronty a zkusí to znovu, nezahodí se. Zámek vyprší
 * po `retry_after` fronty (delší než timeout tahu), takže po pádu workeru nezůstane viset déle,
 * než fronta job znovu vydá.
 */
final readonly class SubjectLock
{
    /** Za kolik sekund se job vrátí, když na subjektu běží jiný. */
    public const int WAIT = 5;

    public function __construct(private string $companyId, private string $subjectType, private string $subjectId) {}

    public function key(): string
    {
        return "assistant-turn:{$this->companyId}:{$this->subjectType}:{$this->subjectId}";
    }

    /**
     * @param  Closure(RunAssistantTurn|RecoverAssistantTurn): mixed  $next
     */
    public function handle(RunAssistantTurn|RecoverAssistantTurn $job, Closure $next): void
    {
        if (! $this->attempt(fn () => $next($job))) {
            $job->release(self::WAIT);
        }
    }

    /**
     * Provede `$callback` pod zámkem subjektu, když ho dostane hned (bez čekání). Vrátí, jestli
     * ho dostal; obsazený zámek znamená, že subjekt právě zpracovává jiný worker.
     *
     * @param-immediately-invoked-callable $callback
     */
    public function attempt(Closure $callback): bool
    {
        $store = Cache::store(config()->string('cache.lock_store'))->getStore();
        $lock = $store instanceof LockProvider
            ? $store->lock($this->key(), app(QueueWorkers::class)->retryAfter())
            : throw new LogicException('Úložiště zámků tahu (cache.lock_store) zámky neumí.');

        if (! $lock->get()) {
            return false;
        }

        try {
            $callback();
        } finally {
            $lock->release();
        }

        return true;
    }
}
