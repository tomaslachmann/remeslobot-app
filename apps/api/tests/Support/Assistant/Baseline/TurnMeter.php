<?php

namespace Tests\Support\Assistant\Baseline;

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Internal\TurnStepKind;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Conversations;
use Tests\Support\ModelCallRecords;

/**
 * Měří jeden tah řemeslníka se slepým fake modelem (#2386). Dotazy jsou všechny dotazy spojení aplikace, rozdělené
 * do úseků podle toho, co tah právě udělal: zavolal model, zapsal krok. Zápis `model_calls` jde jiným spojením.
 *
 * | Úsek | Od | Do |
 * |---|---|---|
 * | `context` | začátek běhu (převzetí tahu) | první volání modelu |
 * | `tool` | krok s rozhodnutím brány | krok s výsledkem volání |
 * | `check` | krok s poslední odpovědí modelu | volání kontroly odpovědi |
 * | `delivery` | volání kontroly | konec běhu |
 */
final class TurnMeter
{
    /** @var array{context: int, tool: int, check: int, delivery: int, other: int} */
    private array $queries = ['context' => 0, 'tool' => 0, 'check' => 0, 'delivery' => 0, 'other' => 0];

    private string $phase = 'context';

    private int $sinceReply = 0;

    private bool $running = false;

    /**
     * Řemeslník scény napíše zprávu, model odpoví `$replies` a nakonec projde kontrola odpovědi.
     *
     * @param  list<Reply>  $replies
     * @return array{TurnCost, FakeModel}
     */
    public static function measure(Appointments $scene, array $replies): array
    {
        TradesmanTurns::scriptedChecks();
        $meter = new self;
        $scripted = array_map(fn (Reply $reply): Closure => function (Prompt $prompt) use ($meter, $reply): Reply {
            $meter->modelCalled();

            return $reply;
        }, $replies);
        $model = FakeModel::swap([...$scripted, function (Prompt $prompt) use ($meter): Reply {
            $meter->checkCalled();

            return ReplyTurns::checkPasses();
        }]);
        Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => 'Podívej se na to.']);
        $callsBefore = ModelCallRecords::all()->pluck('id')->all();
        DB::listen($meter->record(...));

        $meter->running = true;
        $start = hrtime(true);
        TradesmanTurns::run($scene);
        $duration = (hrtime(true) - $start) / 1_000_000;
        $meter->running = false;

        expect($model->remaining())->toBe(0);
        $calls = ModelCallRecords::all()->whereNotIn('id', $callsBefore)->values();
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
            // Volání jdou v těchto scénářích po sobě, sjednocení jejich intervalů je tedy prostý součet.
            harnessMs: $duration - $calls->sum('latency_ms'),
            toolMs: (int) $steps->sum('latency_ms'),
        ), $model];
    }

    private function modelCalled(): void
    {
        if ($this->phase === 'context') {
            $this->phase = 'other';
        }
    }

    /** Dotazy od poslední odpovědi modelu patří kontrole: přesunou se z ostatních. */
    private function checkCalled(): void
    {
        $this->queries['check'] = $this->sinceReply;
        $this->queries['other'] -= $this->sinceReply;
        $this->phase = 'delivery';
    }

    private function record(QueryExecuted $query): void
    {
        if (! $this->running || $query->connectionName !== Connections::APP) {
            return;
        }
        $step = str_contains($query->sql, 'insert into "assistant_turn_steps"');
        if ($step && $this->phase === 'tool' && in_array(TurnStepKind::ToolResult->value, $query->bindings, true)) {
            $this->phase = 'other';
        }
        $this->queries[$this->phase]++;
        $this->sinceReply++;
        if ($step && in_array(TurnStepKind::ModelReply->value, $query->bindings, true)) {
            $this->sinceReply = 0;
        } elseif ($step && in_array(TurnStepKind::GateDecision->value, $query->bindings, true)) {
            $this->phase = 'tool';
        }
    }
}
