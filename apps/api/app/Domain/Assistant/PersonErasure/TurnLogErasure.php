<?php

namespace App\Domain\Assistant\PersonErasure;

use App\Domain\Actions\InvocationPeriod;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Smazání tahů subjektů (`assistant_turns`, #298, ADR 0040). S tahem zanikají jeho kroky (`assistant_turn_steps`)
 * i paměť nástrojů (`assistant_tool_records`), obojí cizím klíčem s kaskádou. Smaže i tah, který ještě běží nebo po pádu
 * workeru nikdy neskončil: jeho kroky drží otisky vstupů nástrojů.
 *
 * Maže retenční role ({@see Connections::RETENTION}, obchází RLS, proto firma výslovně): aplikace na tabulce DELETE
 * nemá. Volá se až po potvrzeném výmazu ({@see EraseTurnLog}). Opakované smazání nic nezmění.
 */
final class TurnLogErasure
{
    /**
     * Tahy nad subjekty `$subjectIds`; `$during` je omezí na období, kdy subjekt člověku patřil.
     *
     * @param  list<string>  $subjectIds
     * @return int kolik tahů se smazalo
     */
    public function subjects(string $companyId, string $subjectType, array $subjectIds, InvocationPeriod $during = new InvocationPeriod): int
    {
        if ($subjectIds === []) {
            return 0;
        }

        return DB::connection(Connections::RETENTION)->table('assistant_turns')
            ->where('company_id', $companyId)->where('subject_type', $subjectType)->whereIn('subject_id', $subjectIds)
            ->whereRaw(...$during->condition())->delete();
    }

    /**
     * Podmínka nad `model_calls`: záznam, ze kterého čte tah firmy, který právě běží (obnova po pádu workeru, kontroly
     * tvrzení). Výmaz takové záznamy nechá, aby cizí běžící tah neskončil zálohou; volat až po {@see subjects()}, tahy
     * vymazaného už mezi nimi nejsou. Je součástí jednoho `DELETE`, takže mezi výběrem a smazáním není okno.
     */
    public function readByRunningTurn(Builder $steps): void
    {
        $steps->from('assistant_turn_steps as steps')->join('assistant_turns as turns', 'turns.id', '=', 'steps.turn_id')
            ->whereColumn('steps.model_call_id', 'model_calls.id')->whereColumn('turns.company_id', 'model_calls.company_id')
            ->where('turns.state', 'running');
    }
}
