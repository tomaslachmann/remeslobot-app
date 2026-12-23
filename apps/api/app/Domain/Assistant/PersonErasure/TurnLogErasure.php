<?php

namespace App\Domain\Assistant\PersonErasure;

use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;

/**
 * Smazání tahů subjektů (`assistant_turns`, #298, ADR 0040). S tahem zanikají jeho kroky (`assistant_turn_steps`)
 * i paměť nástrojů (`assistant_tool_records`), obojí cizím klíčem s kaskádou. Smaže i tah, který ještě běží nebo po pádu
 * workeru nikdy neskončil: jeho kroky drží otisky vstupů nástrojů.
 *
 * Maže retenční role ({@see Connections::RETENTION}, obchází RLS, proto firma výslovně): aplikace na tabulce DELETE
 * nemá. Je to jiné spojení než transakce volajícího, takže smazání platí hned a rollback volajícího ho nevrátí.
 * Opakované smazání nic nezmění.
 */
final class TurnLogErasure
{
    /**
     * @param  list<string>  $subjectIds
     * @return int kolik tahů se smazalo
     */
    public function subjects(string $companyId, string $subjectType, array $subjectIds): int
    {
        if ($subjectIds === []) {
            return 0;
        }

        return DB::connection(Connections::RETENTION)->table('assistant_turns')
            ->where('company_id', $companyId)->where('subject_type', $subjectType)->whereIn('subject_id', $subjectIds)->delete();
    }

    /**
     * Záznamy volání modelu, ze kterých čtou tahy firmy, které právě běží (obnova po pádu workeru, kontroly tvrzení).
     * Výmaz je nechá být, aby cizí běžící tah neskončil zálohou; volat až po {@see subjects()}, tahy vymazaného už mezi
     * nimi nejsou.
     *
     * @return list<string>
     */
    public function runningCallIds(string $companyId): array
    {
        return array_values(array_map(fn (mixed $id): string => is_string($id) ? $id : '', DB::connection(Connections::RETENTION)->table('assistant_turn_steps as steps')
            ->join('assistant_turns as turns', 'turns.id', '=', 'steps.turn_id')
            ->where('turns.company_id', $companyId)->where('turns.state', 'running')->whereNotNull('steps.model_call_id')
            ->distinct()->pluck('steps.model_call_id')->all()));
    }
}
