<?php

namespace Tests\Support\Queue;

use App\Domain\Ai\Model;
use App\Domain\Ai\Prompt;
use App\Support\Tenancy\CompanyContext;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Support\Facades\Cache;
use Tests\Support\ModelCallRecords;

/**
 * Zástupce tahu parťáka (#29) pro test obnovy po pádu workeru, dokud tah neexistuje, a předloha
 * pro `RunAssistantTurn`. Drží se návrhu (`docs/fable/system-nad-agentem.md` §1.3):
 *
 * - odpověď modelu uloží s id záznamu volání jako krok dřív, než provede nástroj (kroky jsou
 *   tu v databázové cache místo `assistant_turn_steps`);
 * - opakuje se podle `retryUntil()`, ne podle počtu pokusů: pád workeru (SIGKILL, OOM) pokus
 *   spotřebuje, ale tah má pokračovat;
 * - `#[MaxExceptions]` a backoff fronty (`config/queue.php`) drží výjimky na uzdě: bez nich by
 *   `retryUntil()` opakoval selhávající volání modelu za peníze dokola až do termínu;
 * - vlastní timeout nemá, platí timeout fronty `assistant`; HTTP timeout volání modelu
 *   (`ai.bedrock.timeout`) je kratší, takže visící volání skončí výjimkou dřív než celý tah.
 *   `#[FailOnTimeout]` by tah po timeoutu místo opakování rovnou ukončil; jestli ho chce, rozhodne #29.
 *
 * Při prvním pokusu uprostřed nástroje zabije proces workeru (SIGKILL jako OOM nebo `kill -9`).
 */
#[MaxExceptions(3)]
final class InterruptedTurn implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $companyId, public string $turnId)
    {
        $this->onQueue('assistant');
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(10);
    }

    public function handle(Model $model): void
    {
        $steps = Cache::store('database');

        if (! $steps->has($this->stepKey('model_reply'))) {
            $reply = CompanyContext::actingFor($this->companyId, fn () => $model->reply(ModelCallRecords::prompt(purpose: Prompt::PURPOSE_TURN)));
            $steps->forever($this->stepKey('model_reply'), $reply->callId);
        }

        if ($steps->add($this->stepKey('worker_killed'), true)) {
            posix_kill(getmypid(), SIGKILL);
        }

        $steps->forever($this->stepKey('tool_result'), true);
    }

    public static function step(string $turnId, string $step): string
    {
        return "turn:{$turnId}:{$step}";
    }

    private function stepKey(string $step): string
    {
        return self::step($this->turnId, $step);
    }
}
