<?php

namespace App\Domain\Assistant\Tools\RecordCost;

use App\Domain\Actions\Actions;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Documents\Totals\SpokenAmount;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;

/** Náklad z výslovného pokynu v rozhovoru řemeslníka (#1460). */
final readonly class RecordCostTool implements TurnTool
{
    public const string NAME = 'record_cost';

    private const string DESCRIPTION = 'Zapíše náklad k zakázce, když tě o to řemeslník výslovně požádá zprávou nebo přepisem. '
        .'Bez fotky: z jeho slov vezmi částku, měnu, stručný popis a případné datum. '
        .'Zakázku vezmi z kontextu, nebo ji najdi přes search_records. Pokud je zakázka, částka nebo měna nejasná, nejdřív se zeptej jen na nejasnost. '
        .'Po úspěšném zápisu zopakuj zapsanou částku a zeptej se jen na doklad, pokud už řemeslník neřekl, že ho nemá. '
        .'Odpověď na otázku o dokladu další náklad nezakládá. Samostatnou fotku účtenky čte read_receipt.';

    public const string NO_JOB = 'Tuhle zakázku ve firmě nenajdu, náklad se nezapsal. Najdi zakázku přes search_records nebo se řemeslníka zeptej.';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(StrictSchema::object([
            'job_id' => ['type' => 'string', 'description' => 'ID jediné určité zakázky z kontextu nebo z výsledku search_records.'],
            'total' => ['type' => 'integer', 'minimum' => 1, 'maximum' => RecordCost::MAX_AMOUNT, 'description' => 'Částka v nejmenší jednotce měny (2 000 Kč = 200000).'],
            'currency' => ['type' => 'string', 'description' => 'Kód měny ISO 4217 velkými písmeny (např. CZK).'],
            'description' => ['type' => 'string', 'description' => 'Krátký popis toho, za co řemeslník utratil, jeho slovy, do '.RecordCost::DESCRIPTION_LIMIT.' znaků.'],
            'purchased_on' => ['type' => ['string', 'null'], 'description' => 'Datum ve tvaru RRRR-MM-DD, pokud ho řekl, jinak null (aktuální den firmy).'],
        ]), StrictSchema::JSON_FLAGS), strict: true);
    }

    public function riskType(): string
    {
        return RecordCost::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $jobId = JobPerson::knownJobId($call, $run->turn);
        if ($jobId === null) {
            return ToolOutcome::error(self::NO_JOB);
        }
        $input = $call->input;
        $total = is_int($input['total'] ?? null) ? $input['total'] : null;
        $currency = self::text($input, 'currency');
        try {
            $result = $this->actions->run($run->actor(), new RecordCost(
                CostOrigin::Spoken,
                fileId: null,
                jobId: $jobId,
                supplier: null,
                purchasedOn: self::text($input, 'purchased_on'),
                total: $total,
                currency: $currency,
                vatAmount: null,
                unclear: [],
                description: self::text($input, 'description'),
            ), $run->idempotencyKey);
        } catch (ModelNotFoundException) {
            return ToolOutcome::error(self::NO_JOB);
        }

        if (! $result->ok() || $total === null || $currency === null) {
            return ToolOutcome::fromAction($result, (string) $result->reason);
        }

        return ToolOutcome::fromAction($result, sprintf(
            'Náklad je zapsaný (cost_id %s), částka %s. Řekni zapsanou částku a zeptej se jen na doklad, pokud řemeslník už neřekl, že ho nemá.',
            Arr::string($result->data, 'cost_id'),
            SpokenAmount::of($total, $currency),
        ));
    }

    /** @param  array<string, mixed>  $input */
    private static function text(array $input, string $key): ?string
    {
        return is_string($input[$key] ?? null) ? $input[$key] : null;
    }
}
