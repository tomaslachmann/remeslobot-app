<?php

namespace App\Domain\Assistant\Modes\Tradesman\Summaries;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Job, který složí shrnutí rozhovoru (#807) ve frontě `assistant` ({@see ConversationSummaryComposer}).
 *
 * - Na rozhovor nejvýš jeden, i během volání modelu (`ShouldBeUnique`, zámek ve sdílené
 *   `cache.lock_store`): druhé shrnutí téhož by jen utratilo peníze. Požadavek, který mezitím
 *   přijde, se zahodí a o nové požádá další záznam.
 * - Zkouší se jednou: shrnutí není povinnost, do té doby platí záznamy v historii.
 * - Vypnuté shrnutí (`ai.conversation_summary.enabled`, testy) nepošle nic a job, který ve frontě
 *   čekal, model nevolá.
 */
final class ComposeConversationSummary implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Zkouší se jednou (moje rozhodnutí, #807). */
    public int $tries = 1;

    /** Pojistka, kdyby se job ztratil: pak se zámek uvolní sám (sekundy); delší než zpoždění a timeout fronty. */
    public int $uniqueFor = 900;

    public function __construct(
        public string $companyId,
        public string $userId,
    ) {
        $this->onQueue('assistant');
    }

    /** Požádá o shrnutí rozhovoru uživatele za `$delay` sekund. */
    public static function request(string $companyId, string $userId, int $delay): void
    {
        if (! config()->boolean('ai.conversation_summary.enabled')) {
            return;
        }
        dispatch((new self(strtolower($companyId), strtolower($userId)))->delay($delay));
    }

    public function uniqueId(): string
    {
        return "{$this->companyId}:{$this->userId}";
    }

    public function uniqueVia(): Repository
    {
        return Cache::store(config()->string('cache.lock_store'));
    }

    public function handle(ConversationSummaryComposer $composer): void
    {
        if (config()->boolean('ai.conversation_summary.enabled')) {
            $composer->compose($this->companyId, $this->userId);
        }
    }
}
