<?php

namespace App\Domain\Assistant;

use App\Support\Queue\QueueWorkers;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Job tahu parťáka nad subjektem ve frontě `assistant` (návrh §1.3, souběh H4; #118).
 *
 * - Pro jeden subjekt firmy běží nejvýš jeden job (`WithoutOverlapping` nad `firma:subjekt`
 *   ve výchozí cache, v provozu databázové). Druhý podnět čeká: job se vrátí do fronty
 *   a zkusí to znovu, nezahodí se. Zámek vyprší po `retry_after` fronty, který je delší než
 *   timeout tahu, takže po pádu workeru nezůstane viset déle, než fronta job znovu vydá.
 * - Opakuje se podle `retryUntil()`, ne podle počtu pokusů: pád workeru (SIGKILL, OOM) pokus
 *   spotřebuje, ale tah má pokračovat. Výjimky (selhání modelu) drží `#[MaxExceptions]`
 *   a backoff fronty, aby se placené volání neopakovalo dokola.
 * - Vlastní timeout nemá, platí timeout fronty `assistant`. Bez `#[FailOnTimeout]`: tah, který
 *   timeout přerušil, další pokus obnoví od posledního kroku.
 *
 * Jeden job je jeden tah. Když po něm zůstaly nezodpovězené vstupy (přišly během tahu),
 * odešle job pro další tah.
 */
#[MaxExceptions(3)]
final class RunAssistantTurn implements ShouldQueue
{
    use Queueable;

    /** Za kolik sekund se job vrátí, když na subjektu běží jiný. */
    private const int WAIT_FOR_RUNNING = 5;

    public function __construct(
        public string $companyId,
        public string $subjectType,
        public string $subjectId,
        public AssistantMode $mode,
    ) {
        $this->onQueue('assistant');
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("{$this->companyId}:{$this->subjectType}:{$this->subjectId}"))
                ->releaseAfter(self::WAIT_FOR_RUNNING)
                ->expireAfter(app(QueueWorkers::class)->retryAfter()),
        ];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(10);
    }

    public function handle(AssistantTurns $turns): void
    {
        if ($turns->run($this->companyId, $this->subjectType, $this->subjectId, $this->mode)) {
            dispatch(new self($this->companyId, $this->subjectType, $this->subjectId, $this->mode));
        }
    }
}
