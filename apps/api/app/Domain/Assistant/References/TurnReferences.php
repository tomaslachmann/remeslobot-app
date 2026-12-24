<?php

namespace App\Domain\Assistant\References;

use App\Domain\Actions\InvocationPeriod;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ToolMemory\SnapshotVersions;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Drawer\Records\RecordAddress;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;

/**
 * Se kterými záznamy tah pracoval (#1569): jediné místo, které tuhle stopu zapisuje i čte. U každého volání nástroje
 * zůstane v kroku tahu seznam ID (`assistant_turn_steps.record_ids`): ID ze vstupu volání (holé UUID i adresa záznamu
 * `druh/uuid`) a to, čeho se týká výsledek ({@see SnapshotVersions::of()}: dotčené záznamy, čekající karta, agregáty
 * zapsané akcí volání). Jsou to fakta z dat, text se nečte (ADR 0041). Jen ID, takže zůstanou s kostrou kroku i po
 * retenci volání modelu a paměti nástrojů (ADR 0040).
 *
 * Podle ní výmaz člověka najde tahy rozhovoru řemeslníka, ve kterých Bára pracovala s vymazaným nebo s jeho věcí.
 * Krok starší než tato stopa ji nemá a jeho tah se podle ní nenajde (data se nedoplňují).
 */
final class TurnReferences
{
    /**
     * Stopa volání `$call` s výsledkem `$outcome` pro krok tahu, malými písmeny a bez opakování; `null`, když volání
     * žádné ID nenese. Odmítnuté volání má stopu ze vstupu: model s tím ID pracoval, i když se nic neprovedlo.
     *
     * @return non-empty-list<string>|null
     */
    public function of(AssistantTurn $turn, ToolCall $call, ToolOutcome $outcome): ?array
    {
        $ids = [];
        $input = $call->input;
        array_walk_recursive($input, function (mixed $value) use (&$ids): void {
            $id = is_string($value) ? RecordAddress::idOf($value) : null;
            if ($id !== null) {
                $ids[] = $id;
            }
        });
        $about = CompanyContext::run($turn->companyId, fn (): array => array_keys(SnapshotVersions::of($outcome)));
        $ids = array_values(array_unique(array_map(strtolower(...), [...$ids, ...$about])));

        return $ids === [] ? null : $ids;
    }

    /**
     * Tahy firmy z kontextu, jejichž některé volání z období `$during` neslo některé z `$recordIds`. Období se
     * porovnává s ID kroku (uuid7) jako u záznamů příkazů.
     *
     * @param  list<string>  $recordIds
     * @return list<string>
     */
    public function turns(array $recordIds, InvocationPeriod $during = new InvocationPeriod): array
    {
        if ($recordIds === []) {
            return [];
        }
        [$within, $bounds] = $during->condition();

        /** @var list<string> */
        return DB::table('assistant_turn_steps')->where('company_id', CompanyContext::active())
            ->whereRaw('jsonb_exists_any(record_ids, cast(? as text[]))', ['{'.implode(',', array_map(strtolower(...), $recordIds)).'}'])
            ->whereRaw($within, $bounds)->distinct()->orderBy('turn_id')->pluck('turn_id')->all();
    }
}
