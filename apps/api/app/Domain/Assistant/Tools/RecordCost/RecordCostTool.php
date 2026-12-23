<?php

namespace App\Domain\Assistant\Tools\RecordCost;

use App\Domain\Actions\Actions;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\InvocationKeys;
use App\Domain\Actions\Rejection;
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
use App\Domain\Units\Money\MoneyInput;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;

/** Náklad z výslovného pokynu v rozhovoru řemeslníka (#1460). Částku bere jako číslo, jak zní ({@see MoneyInput}, #2080). */
final readonly class RecordCostTool implements TurnTool
{
    public const string NAME = 'record_cost';

    private const string DESCRIPTION = 'Zapíše náklad k zakázce nebo režii, když tě o to řemeslník výslovně požádá zprávou nebo přepisem. '
        .'Bez fotky: z jeho slov vezmi částku, měnu, stručný popis a případné datum. '
        .'Zakázku vezmi z kontextu, nebo ji najdi přes search_records. Pokud je jasné, že výdaj nepatří k žádné zakázce, zapiš ho jako režii. Pokud není jasná zakázka, režie, částka nebo měna, nejdřív se zeptej jen na nejasnost. '
        .'Po úspěšném zápisu zopakuj zapsanou částku a zeptej se jen na doklad, pokud už řemeslník neřekl, že ho nemá. '
        .'Odpověď na otázku o dokladu další náklad nezakládá. Samostatnou fotku účtenky čte read_receipt. '
        .'Když řemeslník opravuje už zapsaný náklad („bylo to 2 500, ne 2 000“), oprav ho přes clarify_cost; nový náklad tím nevzniká. '
        .'Dřív zrušený náklad nezapisuj znovu (po vrácení původního by platil dvakrát): vrací ho cancel_cost s restore true, nebo tlačítko Vrátit u zrušení v šuplíku v deníku tvých kroků.';

    public const string NO_JOB = 'Tuhle zakázku ve firmě nenajdu, náklad se nezapsal. Najdi zakázku přes search_records nebo se řemeslníka zeptej.';

    /** Co je pole `total`; jednotku doplní {@see MoneyInput::schema()}. TODO(#746): změna textu pro model bez evalu. */
    private const string TOTAL_MEANING = 'Částka, jak ji řekl řemeslník, v měně z currency.';

    public const string INVALID_TOTAL = 'Náklad se nezapsal: '.MoneyInput::INVALID;

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(StrictSchema::object([
            'job_id' => ['type' => ['string', 'null'], 'description' => 'ID jediné určité zakázky z kontextu nebo z výsledku search_records. Pro režii null.'],
            'overhead' => ['type' => 'boolean', 'description' => 'True jen při jasném výdaji bez zakázky (režie). Jinak false.'],
            'total' => MoneyInput::schema(self::TOTAL_MEANING),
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
        $input = $call->input;
        $overhead = ($input['overhead'] ?? false) === true;
        if ($overhead !== (($input['job_id'] ?? null) === null)) {
            return ToolOutcome::error('Náklad se nezapsal. Zeptej se, ke které zakázce patří, nebo jestli je to režie.');
        }
        $jobId = $overhead ? null : JobPerson::knownJobId($call, $run->turn);
        if (! $overhead && $jobId === null) {
            return ToolOutcome::error(self::NO_JOB);
        }
        // Převod jednou, u vstupu: náklad dál nese nejmenší jednotku měny.
        $total = MoneyInput::minorUnits($input['total'] ?? null);
        if ($total === null) {
            return ToolOutcome::error(self::INVALID_TOTAL);
        }
        $currency = self::text($input, 'currency');
        $description = self::text($input, 'description');
        $purchasedOn = self::text($input, 'purchased_on');
        $key = InvocationKeys::fromMessage('cost', $run->turn->lastInput(), $jobId ?? 'overhead', (string) $total, hash('sha256', $currency ?? ''));
        try {
            // Opravitelný popis a datum nejsou v klíči. Před zápisem ověř, že odmítnutí klíč neobsadí.
            CostOrigin::assertSpokenDescription($description);
            CompanyContext::run($run->turn->companyId, fn () => RecordCost::assertDate($purchasedOn));
            $result = $this->actions->run($run->actor(), new RecordCost(
                CostOrigin::Spoken,
                fileId: null,
                jobId: $jobId,
                supplier: null,
                purchasedOn: $purchasedOn,
                total: $total,
                currency: $currency,
                vatAmount: null,
                unclear: [],
                description: $description,
            ), $key);
        } catch (IdempotencyKeyConflict) {
            // Model může při opakování změnit popis či datum. Tentýž náklad z téže zprávy už se nepřepíše.
            $result = $this->actions->completed($run->actor(), RecordCost::class, $key);
            if ($result === null) {
                return ToolOutcome::error('Náklad se tímto voláním nezapsal. Zápis stejného nákladu z této zprávy už byl zpracován nebo právě probíhá.');
            }
        } catch (Rejection $rejection) {
            return ToolOutcome::error('Náklad se nezapsal. '.$rejection->getMessage());
        } catch (ModelNotFoundException) {
            return ToolOutcome::error(self::NO_JOB);
        }

        if (! $result->ok() || $currency === null) {
            return ToolOutcome::fromAction($result, 'Náklad se nezapsal. '.(string) $result->reason);
        }

        $text = $result->replayed
            ? 'Náklad už je zapsaný (cost_id %s), částka %s. Nic nového se nezapsalo. Pokud ses ještě nezeptala na doklad a řemeslník neřekl, že ho nemá, zeptej se jen na něj.'
            : 'Náklad je zapsaný (cost_id %s), částka %s. Řekni zapsanou částku a zeptej se jen na doklad, pokud řemeslník už neřekl, že ho nemá.';

        return ToolOutcome::fromAction($result, sprintf(
            $text,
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
