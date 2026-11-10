<?php

namespace App\Domain\Assistant\Tools\GetTotal;

use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\RecordFilterGuide;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordKinds;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\Model;

/**
 * Čtecí nástroj `get_total` (#930, „kolik jsem letos vyfakturoval“): součet míry druhu nad záznamy
 * podle filtrů (CONTEXT: Součet záznamů). Sčítá registr ({@see RecordKinds::total()}), Bára nikdy; ona
 * dostane `{total_id, value, currency, count}` a do věty číslo nepřepisuje, jen na něj ukáže místem
 * `{total:n}` v `answer_search`, které dosadí kód přepočtem.
 *
 * Co jde sečíst, skládá při startu z registru ({@see RecordKind::measures()}, {@see RecordFilterGuide});
 * druh bez míry, cizí míru a součet od člena, který není vlastník, odmítne registr dřív, než se cokoli načte.
 *
 * Režim jen `drawer_search`. TODO(#923): do rozhovoru až s kontrolou částek v textu tahu, jinak by částka šla bez kontroly.
 */
final readonly class GetTotalTool implements Free, TurnTool
{
    public const string NAME = 'get_total';

    /** Co Bára s výsledkem udělá; číslo do věty nepatří (zakladatel: „Součty počítá kód, model nepíše SQL.“). */
    private const string USE = 'Číslo do věty neopisuj. V answer_search napiš na jeho místo {total:n} a total_id dej do totals, n je jeho pořadí; částku doplní kód.';

    private Tool $definition;

    public function __construct(private RecordKinds $kinds)
    {
        $summable = array_values(array_filter($kinds->all(), fn (RecordKind $kind) => $kind->measures() !== []));
        $fields = array_values(array_unique(array_merge(...array_map(fn (RecordKind $kind) => $kind->filters()->fields(), $summable))));

        $this->definition = new Tool(
            self::NAME,
            'Spočítá součet ze šuplíku: kolik dává míra nad záznamy jednoho druhu, které odpovídají filtrům. Sčítá kód, ty ne. '
                .($summable === [] ? 'Zatím nejde sčítat nic.' : 'Sčítat jde: '.implode('; ', array_map(self::measures(...), $summable)).'.'),
            json_encode(['type' => 'object', 'properties' => [
                'kind' => ['type' => 'string', 'enum' => $kinds->names(), 'description' => 'Druh záznamů.'],
                'measure' => ['type' => 'string', 'description' => 'Co sečíst, jméno míry u druhu.'],
                'filters' => ['type' => 'object', 'properties' => (object) RecordFilterGuide::of($kinds)->properties($fields), 'additionalProperties' => false, 'description' => 'Jen pole, která zvolený druh má.'],
            ], 'required' => ['kind', 'measure']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        );
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return $this->definition;
    }

    public function riskType(): string
    {
        return self::class;
    }

    /** Rozsah určuje režim, ne argument modelu. */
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
        return [AssistantMode::DrawerSearch];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $input = $call->input;
        $kind = is_string($input['kind'] ?? null) ? $input['kind'] : '';
        $measure = is_string($input['measure'] ?? null) ? $input['measure'] : '';
        $filters = is_array($input['filters'] ?? null) ? array_filter($input['filters'], is_string(...), ARRAY_FILTER_USE_KEY) : [];

        return CompanyContext::run($run->turn->companyId, function () use ($kind, $measure, $filters, $run): ToolOutcome {
            try {
                $total = $this->kinds->total($kind, $measure, $filters, $run->actor());
            } catch (Rejection $rejection) {
                return ToolOutcome::error($rejection->getMessage());
            }

            return SourcedResult::of(self::NAME, [...$total->toArray(), 'use' => self::USE]);
        });
    }

    /**
     * Co druh sčítá a čím jde součet zúžit: „jobs: invoiced (Kolik je vyfakturováno) podle from, to“.
     *
     * @param  RecordKind<Model>  $kind
     */
    private static function measures(RecordKind $kind): string
    {
        $measures = array_map(fn ($measure) => "{$measure->name} ({$measure->description})", $kind->measures());

        return $kind->name().': '.implode(', ', $measures).' podle '.implode(', ', $kind->filters()->fields());
    }
}
