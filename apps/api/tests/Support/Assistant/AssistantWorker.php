<?php

namespace Tests\Support\Assistant;

use Symfony\Component\Process\Process;
use Tests\Support\AppProcess;

/**
 * Worker fronty `assistant` jako samostatný proces, jak běží v docker-compose (`workers:run`),
 * s testovacími moduly tahu a bez čekání na prázdné frontě. Výchozí cache zůstává `array` z testů:
 * zámek subjektu je v databázové cache sám (`cache.lock_store`). Fake model každého procesu je
 * jiný; kolikrát se model opravdu volal, ukáže `model_calls`.
 *
 * Scénáře fake modelu:
 * - `kill`: model zavolá `lookup` a worker uprostřed nástroje spadne (SIGKILL);
 * - `finish`: model odpoví textem;
 * - `blocking`: odpověď počká na poradní zámek {@see self::MODEL_LOCK}, který drží test;
 * - `idle`: model nemá žádnou odpověď (zavolat ho je chyba jobu).
 */
final class AssistantWorker
{
    public const int MODEL_LOCK = 4242;

    /** Poradní zámek, na který čeká zadržený worker ({@see self::startHeld()}) před čtením fronty. */
    public const int START_LOCK = 4243;

    private const string SCRIPT = <<<'PHP'
        [, $name, $scenario, $retryAfter, $held] = $argv;
        config([
            'queue.default' => 'database',
            'queue.connections.database.retry_after' => (int) $retryAfter,
            'queue.workers.reserve' => 1,
            'queue.workers.queues.assistant.timeout' => (int) $retryAfter - 1,
        ]);
        Illuminate\Support\Facades\DB::statement("select set_config('application_name', ?, false)", [$name]);
        Tests\Support\Assistant\Turns::registerTestModules();
        Tests\Support\Assistant\LookupTool::$killOnce = $scenario === 'kill';
        App\Domain\Ai\FakeModel::swap(match ($scenario) {
            'kill' => [App\Domain\Ai\Reply::withToolCall('lookup', [], id: 'call_lookup')],
            'finish' => [App\Domain\Ai\Reply::withText('Předám to.'), Tests\Support\Assistant\ReplyTurns::forcedFails()],
            'blocking' => [function () {
                Illuminate\Support\Facades\DB::select('select pg_advisory_lock(?)', [Tests\Support\Assistant\AssistantWorker::MODEL_LOCK]);
                Illuminate\Support\Facades\DB::select('select pg_advisory_unlock(?)', [Tests\Support\Assistant\AssistantWorker::MODEL_LOCK]);

                return App\Domain\Ai\Reply::withText('Předám to.');
            }, Tests\Support\Assistant\ReplyTurns::forcedFails()],
            'idle' => [],
        });
        if ($held === '1') {
            // Před každým čtením fronty (`Looping`); po uvolnění zámku projde hned.
            Illuminate\Support\Facades\Event::listen(Illuminate\Queue\Events\Looping::class, function () {
                Illuminate\Support\Facades\DB::select('select pg_advisory_lock(?)', [Tests\Support\Assistant\AssistantWorker::START_LOCK]);
                Illuminate\Support\Facades\DB::select('select pg_advisory_unlock(?)', [Tests\Support\Assistant\AssistantWorker::START_LOCK]);
            });
        }
        exit(Illuminate\Support\Facades\Artisan::call('workers:run', ['queue' => 'assistant', '--sleep' => 0, '--stop-when-empty' => true]));
        PHP;

    /** Spustí worker a nečeká na něj. */
    public static function start(string $name, string $scenario, int $retryAfter = 210): Process
    {
        return AppProcess::start(self::SCRIPT, [$name, $scenario, (string) $retryAfter, '0']);
    }

    /**
     * Spustí worker, který se zavede a frontu přečte, až test uvolní {@see self::START_LOCK};
     * test zámek drží předem. Zavedení aplikace ani workeru tak nepadne do měřeného okna.
     */
    public static function startHeld(string $name, string $scenario, int $retryAfter = 210): Process
    {
        return AppProcess::start(self::SCRIPT, [$name, $scenario, (string) $retryAfter, '1']);
    }

    /** Spustí worker a počká, až skončí (i signálem). */
    public static function run(string $name, string $scenario, int $retryAfter = 210): Process
    {
        return AppProcess::run(self::SCRIPT, [$name, $scenario, (string) $retryAfter, '0']);
    }
}
