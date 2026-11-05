<?php

namespace App\Domain\Assistant\Modes\Tradesman\Changes;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Job, který připraví větu o změnách předem (#461) ve frontě `assistant` ({@see ChangeSentencePreparation}).
 *
 * - Na rozhovor čeká ve frontě nejvýš jeden: další požadavek, než job začne, se zahodí
 *   (`ShouldBeUniqueUntilProcessing`, zámek ve sdílené `cache.lock_store`). Job vezme změny
 *   až při běhu, takže pokryje i věci, které mezitím přibyly; co přibude během volání modelu,
 *   pošle další job.
 * - Zkouší se jednou: věta je zrychlení, ne povinnost. Když selže, platí věta z kódu a při
 *   příštím otevření aplikace se požádá znovu.
 * - Vypnutá příprava (`ai.change_sentence.prepare`, testy) nepošle nic.
 */
final class PrepareChangeSentence implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** Zkouší se jednou (moje rozhodnutí, #461). */
    public int $tries = 1;

    /** Pojistka, kdyby se job ztratil dřív, než začne: pak se zámek uvolní sám (sekundy). */
    public int $uniqueFor = 600;

    public function __construct(
        public string $companyId,
        public string $userId,
        public int $limit = ChangeSentencePreparation::DAILY_LIMIT,
    ) {
        $this->onQueue('assistant');
    }

    /** Požádá o přípravu věty pro rozhovor uživatele, za `$delay` sekund, pod stropem pokusů `$limit`. */
    public static function request(string $companyId, string $userId, int $delay = 0, int $limit = ChangeSentencePreparation::DAILY_LIMIT): void
    {
        if (! config()->boolean('ai.change_sentence.prepare')) {
            return;
        }
        $job = new self(strtolower($companyId), strtolower($userId), $limit);
        dispatch($delay > 0 ? $job->delay($delay) : $job);
    }

    public function uniqueId(): string
    {
        return "{$this->companyId}:{$this->userId}";
    }

    public function uniqueVia(): Repository
    {
        return Cache::store(config()->string('cache.lock_store'));
    }

    public function handle(ChangeSentencePreparation $preparation): void
    {
        $preparation->prepare($this->companyId, $this->userId, $this->limit);
    }
}
