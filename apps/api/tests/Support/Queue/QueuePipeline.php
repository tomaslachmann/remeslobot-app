<?php

namespace Tests\Support\Queue;

use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use stdClass;
use Symfony\Component\Process\Process;
use Tests\Support\AppProcess;
use Tests\Support\Outbound;

/**
 * Cesta zprávy z výlohy přes fronty jako v docker-compose (#357): konzumenti logu
 * (`events:work`), worker fronty `assistant` s fake modelem a worker fronty `default`
 * (odeslání), každý jako samostatný proces. Měří prodlevu z časů zápisu (čas zprávy a tahu
 * z hodin databáze, odeslání z `updated_at` odeslané zprávy; čas události má jen sekundy):
 *
 * - `before_turn`: příchozí zpráva zapsaná → tah založený (konzument a fronta `assistant`);
 * - `turn`: tah založený → odpověď zařazená (tah sám: jedno volání fake modelu a šablona);
 * - `after_turn`: odpověď zařazená → odeslaná (fronta `default`, převzetí a odeslání).
 */
final class QueuePipeline
{
    private const string SCRIPT = <<<'PHP'
        [, $command, $queue, $sleep] = $argv;
        config(['queue.default' => 'database']);
        Illuminate\Support\Facades\DB::statement("select set_config('application_name', ?, false)", [Tests\Support\Queue\QueuePipeline::APPLICATION]);
        App\Domain\Ai\FakeModel::swap(array_fill(0, 1000, App\Domain\Ai\Reply::withText('Předám to.')));
        $arguments = ($queue === '' ? [] : ['queue' => $queue]) + ($sleep === '' ? [] : ['--sleep' => (int) $sleep]);
        exit(Illuminate\Support\Facades\Artisan::call($command, $arguments));
        PHP;

    public const string APPLICATION = 'queue-pipeline';

    /** Jak dlouho nejvýš čekat na odeslanou odpověď jedné zprávy (sekundy). */
    private const int TIMEOUT = 20;

    /** @var list<Process> */
    private array $processes;

    private int $customers = 0;

    /**
     * Spustí procesy; `$sleep` je nejdelší čekání na prázdné frontě (pojistka za probuzením),
     * `null` nechá výchozí hodnotu příkazů jako v docker-compose.
     */
    public function __construct(private readonly Company $company, ?int $sleep = null)
    {
        $sleep = $sleep === null ? '' : (string) $sleep;
        $this->processes = [
            AppProcess::start(self::SCRIPT, ['events:work', '', $sleep]),
            AppProcess::start(self::SCRIPT, ['workers:run', 'assistant', $sleep]),
            AppProcess::start(self::SCRIPT, ['workers:run', 'default', $sleep]),
        ];
        // Konzument tahů začíná od chvíle, kdy poprvé běží (StartFrom::Now): dřívější zprávu by přeskočil.
        // Upozornění z doby před LISTEN by proces neviděl: měří se, až všechny procesy čekají.
        $this->until(fn () => DB::connection(Connections::OWNER)->table('event_consumers')->where('name', 'assistant.room_turns')->exists()
            && $this->listening() === count($this->processes), 'Procesy nenaběhly');
    }

    /**
     * Po náhodné pauze (fáze pollingu nesmí ladit s předchozí zprávou) napíše nový zákazník
     * do výlohy a počká, až odpověď odejde.
     *
     * @return array{before_turn: float, turn: float, after_turn: float}
     */
    public function sample(): array
    {
        usleep(random_int(200_000, 1_000_000));
        $customer = Outbound::customer($this->company, 'storefront', sprintf('+42073100%04d', ++$this->customers));

        return $this->until(fn () => $this->legs($customer['input']), 'Odpověď neodešla');
    }

    /**
     * Medián, nejmenší a největší hodnota každého úseku v sekundách.
     *
     * @param  non-empty-list<array{before_turn: float, turn: float, after_turn: float}>  $samples
     * @return array<'before_turn'|'turn'|'after_turn', array{median: float, min: float, max: float}>
     */
    public static function summary(array $samples): array
    {
        $summary = [];
        foreach (['before_turn', 'turn', 'after_turn'] as $leg) {
            $values = array_column($samples, $leg);
            sort($values);
            $middle = intdiv(count($values), 2);
            $median = count($values) % 2 === 1 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
            $summary[$leg] = ['median' => $median, 'min' => $values[0], 'max' => $values[count($values) - 1]];
        }

        return $summary;
    }

    public function stop(): void
    {
        foreach ($this->processes as $process) {
            $process->stop(10, SIGTERM);
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $done
     * @return T
     */
    private function until(callable $done, string $failure): mixed
    {
        $deadline = microtime(true) + self::TIMEOUT;

        while (($result = $done()) === null || $result === false) {
            foreach ($this->processes as $process) {
                if (! $process->isRunning()) {
                    throw new RuntimeException("{$failure}: proces skončil. ".$process->getOutput().$process->getErrorOutput());
                }
            }
            if (microtime(true) > $deadline) {
                throw new RuntimeException("{$failure} do ".self::TIMEOUT.' s.');
            }
            usleep(10_000);
        }

        return $result;
    }

    /** Kolik procesů čeká na upozornění (spojení nečinné po `LISTEN` nebo po kontrole, že poslouchá). */
    private function listening(): int
    {
        $owner = DB::connection(Connections::OWNER);
        $owner->statement('select pg_stat_clear_snapshot()');

        return (int) $owner->scalar(
            "select count(*) from pg_stat_activity where application_name = ? and state = 'idle' and (query like 'listen %' or query like '%pg_listening_channels%')",
            [self::APPLICATION],
        );
    }

    /** @return array{before_turn: float, turn: float, after_turn: float}|null */
    private function legs(string $inputId): ?array
    {
        $row = CompanyContext::run($this->company->id, fn () => DB::selectOne(<<<'SQL'
            select extract(epoch from t.created_at - i.created_at)::float8 as before_turn,
                   extract(epoch from o.created_at - t.created_at)::float8 as turn,
                   extract(epoch from o.updated_at - o.created_at)::float8 as after_turn
            from room_messages i
            join lateral (select created_at from assistant_turns where subject_id = i.room_id order by created_at limit 1) t on true
            join room_messages o on o.room_id = i.room_id and o.direction = 'outbound' and o.status = 'sent'
            where i.id = ?
            SQL, [$inputId]));

        return $row instanceof stdClass
            ? ['before_turn' => (float) $row->before_turn, 'turn' => (float) $row->turn, 'after_turn' => (float) $row->after_turn]
            : null;
    }
}
