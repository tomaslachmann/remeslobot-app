<?php

namespace App\Domain\Assistant\Tools\GetTotal;

use App\Domain\Actions\Actor;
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
use App\Domain\Drawer\Records\RecordTotal;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\Model;

/**
 * Čtecí nástroj `get_total` (#930, „kolik jsem letos vyfakturoval“): součet míry druhu nad záznamy
 * podle filtrů (CONTEXT: Součet záznamů). Sčítá registr ({@see RecordKinds::total()}), Bára nikdy; ona
 * dostane `{total_id, value, currency, count, phrase}`. Jak částku řekne, říká cesta odpovědi režimu:
 * v Šuplíku ukáže místem `{total:n}` v `answer_search`, které dosadí kód přepočtem; v rozhovoru ji řekne
 * jako `phrase` a odpověď jde řemeslníkovi až po kontrole částek (`TotalsCheck`, #923).
 *
 * Co jde sečíst, skládá při startu z registru ({@see RecordKind::measures()}, {@see RecordFilterGuide});
 * druh bez míry, cizí míru a součet od člena, který není vlastník, odmítne registr dřív, než se cokoli načte
 * (zakladatel 9. 11. 2026: „Finance jen majitel“). Zákazník nástroj nemá.
 */
final readonly class GetTotalTool implements Free, TurnTool
{
    public const string NAME = 'get_total';

    /** Co Bára s výsledkem udělá (zakladatel: „Součty počítá kód, model nepíše SQL.“); jak částku řekne, říká cesta odpovědi režimu. */
    private const string USE = 'Sečetl to kód, ty nic nepřepočítávej ani nezaokrouhluj. Částka tak, jak se řekne, je v phrase.';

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
        return [AssistantMode::DrawerSearch, AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        return CompanyContext::run($run->turn->companyId, function () use ($call, $run): ToolOutcome {
            try {
                $total = self::total($this->kinds, $call, $run->actor());
            } catch (Rejection $rejection) {
                return ToolOutcome::error($rejection->getMessage());
            }

            // Mezi zprávami může přijít platba: součet se v paměti nástrojů nepřehraje, Bára ho spočítá znovu (#1663).
            return SourcedResult::of(self::NAME, [...$total->toArray(), 'phrase' => $total->phrase(), 'use' => self::USE])->inputOnly();
        });
    }

    /**
     * Součet, o který volání žádá, spočítaný registrem za `$actor`; ve firmě z `CompanyContext::run()`
     * volajícího. Stejně ho spočítá i kontrola částek v rozhovoru, ne z textu výsledku.
     *
     * @throws Rejection registr součet odmítl (viz {@see RecordKinds::total()})
     */
    public static function total(RecordKinds $kinds, ToolCall $call, Actor $actor): RecordTotal
    {
        $input = $call->input;
        $kind = is_string($input['kind'] ?? null) ? $input['kind'] : '';
        $measure = is_string($input['measure'] ?? null) ? $input['measure'] : '';
        $filters = is_array($input['filters'] ?? null) ? array_filter($input['filters'], is_string(...), ARRAY_FILTER_USE_KEY) : [];

        return $kinds->total($kind, $measure, $filters, $actor);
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
