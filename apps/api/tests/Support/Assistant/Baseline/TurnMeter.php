<?php

namespace Tests\Support\Assistant\Baseline;

use App\Domain\Ai\Calls\CallMeasurement;
use App\Domain\Ai\Calls\CallMeter;
use App\Domain\Ai\Calls\CallMeters;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Internal\TurnStepKind;
use App\Domain\Assistant\Outgoing\TradesmanAnswer\TradesmanAnswerChannel;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Conversations;
use Tests\Support\ModelCallRecords;

/**
 * Měří jeden tah řemeslníka se slepým fake modelem (#2386). Dotazy jsou všechny dotazy spojení aplikace, rozdělené
 * do úseků podle toho, co tah právě udělal: zavolal model, zapsal krok. Zápis kroků a `model_calls` jde jiným spojením.
 *
 * | Úsek | Od | Do |
 * |---|---|---|
 * | `context` | začátek běhu (převzetí tahu) | první volání modelu |
 * | `tool` | krok s rozhodnutím brány | krok s výsledkem volání |
 * | `check` | krok s poslední odpovědí modelu | volání kontroly odpovědi |
 * | `delivery` | první volání kontroly | konec běhu |
 *
 * Kontrola běží, jen když má proti čemu ({@see TradesmanAnswerChannel::checks()}); bez ní je `check` prázdný
 * a `delivery` začíná krokem s poslední odpovědí.
 */
final class TurnMeter implements CallMeter
{
    /** @var array<int, float> začátek v ms podle identity promptu, který dostal fake */
    private array $starts = [];

    /** @var list<array{float, int}> začátek v ms a délka každého volání modelu */
    private array $intervals = [];

    /** @var array{context: int, tool: int, check: int, delivery: int, other: int} */
    private array $queries = ['context' => 0, 'tool' => 0, 'check' => 0, 'delivery' => 0, 'other' => 0];

    private string $phase = 'context';

    private int $sinceReply = 0;

    private bool $checked = false;

    private bool $running = false;

    /**
     * Řemeslník scény napíše zprávu a model odpoví `$replies`; případná kontrola odpovědi vrátí `$checks`, bez nich projde.
     *
     * @param  list<Reply>  $replies
     * @param  list<Reply>|null  $checks  verdikty kontroly poslední odpovědi, druhý je opakování po nálezu (#2381)
     * @return array{TurnCost, FakeModel}
     */
    public static function measure(Appointments $scene, array $replies, ?array $checks = null): array
    {
        $checks ??= [ReplyTurns::checkPasses()];
        BlindFake::scriptedRepeats();
        TradesmanTurns::scriptedChecks();
        $meter = new self;
        $scripted = array_map(fn (Reply $reply): Closure => function (Prompt $prompt) use ($meter, $reply): Reply {
            $meter->starts[spl_object_id($prompt)] = hrtime(true) / 1_000_000;
            $meter->modelCalled();

            return $reply;
        }, $replies);
        $checked = array_map(fn (Reply $verdict): Closure => function (Prompt $prompt) use ($meter, $verdict): Reply {
            $meter->starts[spl_object_id($prompt)] = hrtime(true) / 1_000_000;
            $meter->checkCalled();

            return $verdict;
        }, $checks);
        $model = FakeModel::swap([...$scripted, ...$checked]);
        Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => 'Podívej se na to.']);
        $callsBefore = ModelCallRecords::all()->pluck('id')->all();
        $meters = app(CallMeters::class);
        DB::listen($meter->record(...));

        $meter->running = true;
        $start = hrtime(true) / 1_000_000;
        $meters->during($meter, fn () => TradesmanTurns::run($scene));
        $duration = hrtime(true) / 1_000_000 - $start;
        $meter->running = false;

        expect($model->remaining())->toBe($meter->checked ? 0 : count($checks));
        if (! $meter->checked) {
            $meter->queries['delivery'] = $meter->sinceReply;
            $meter->queries['other'] -= $meter->sinceReply;
        }
        $calls = ModelCallRecords::all()->whereNotIn('id', $callsBefore)->values();
        expect($meter->intervals)->toHaveCount(count($model->prompts()));
        $intervals = array_map(fn (array $interval) => [$interval[0] - $start, $interval[1]], $meter->intervals);
        $turns = Turns::all($scene->company);
        $turn = end($turns);
        expect($turn->state)->toBe('done');
        $steps = CompanyContext::run($scene->company->id, fn () => DB::table('assistant_turn_steps')->where('turn_id', $turn->id)->get());
        $characters = fn (bool $ofTurn): int => (int) $calls->filter(fn (object $call) => ($call->purpose === Prompt::PURPOSE_TURN) === $ofTurn)
            ->sum(fn (object $call) => mb_strlen((string) $call->request));

        return [new TurnCost(
            rounds: $steps->where('kind', TurnStepKind::ModelReply->value)->count(),
            purposes: $calls->pluck('purpose')->all(),
            queries: array_sum($meter->queries),
            contextQueries: $meter->queries['context'],
            toolQueries: $meter->queries['tool'],
            checkQueries: $meter->queries['check'],
            deliveryQueries: $meter->queries['delivery'],
            turnCharacters: $characters(true),
            checkCharacters: $characters(false),
            harnessMs: TurnCost::harnessMs($duration, $intervals),
            toolMs: (int) $steps->sum('latency_ms'),
        ), $model];
    }

    public function admit(Prompt $prompt): void {}

    public function measured(Prompt $prompt, CallMeasurement $call): void
    {
        // Před adaptérem může model doplnit úsilí a vytvořit nový prompt. Proto začátek bere až fake.
        $this->intervals[] = [$this->starts[spl_object_id($prompt)], $call->latencyMs];
    }

    private function modelCalled(): void
    {
        if ($this->phase === 'context') {
            $this->phase = 'other';
        }
    }

    /** Dotazy od poslední odpovědi modelu patří první kontrole: přesunou se z ostatních. Její opakování je už za ní. */
    private function checkCalled(): void
    {
        if ($this->checked) {
            return;
        }
        $this->queries['check'] = $this->sinceReply;
        $this->queries['other'] -= $this->sinceReply;
        $this->phase = 'delivery';
        $this->checked = true;
    }

    /** Kroky tahu zapisuje spojení logu: úsek se pozná ze všech spojení, počítají se jen dotazy spojení aplikace. */
    private function record(QueryExecuted $query): void
    {
        if (! $this->running) {
            return;
        }
        $step = fn (TurnStepKind $kind): bool => str_contains($query->sql, 'insert into "assistant_turn_steps"') && in_array($kind->value, $query->bindings, true);
        if ($step(TurnStepKind::ModelReply)) {
            $this->sinceReply = 0;
        } elseif ($step(TurnStepKind::GateDecision)) {
            $this->phase = 'tool';
        } elseif ($step(TurnStepKind::ToolResult)) {
            $this->phase = 'other';
        } elseif ($query->connectionName === Connections::APP) {
            $this->queries[$this->phase]++;
            $this->sinceReply++;
        }
    }
}
