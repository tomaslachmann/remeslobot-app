<?php

namespace Tests\Support\Assistant;

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\ToolMemory\ToolRecord;
use App\Domain\Assistant\Tools\ListCalendarEntries\ListCalendarEntriesTool;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;

/**
 * Paměť nástrojů v testech (#1660): tah řemeslníka, čtení uložených záznamů, odvozený fake (id z bloku v promptu)
 * a dřívější tahy jiného druhu založené přímo v databázi (jiný režim, tah z podnětu, nový pokus o zprávu).
 */
final class ToolMemories
{
    /** Řemeslník scény napíše `$said` a model v tahu odpoví `$replies`, nakonec textem; vrátí model tahu. */
    public static function say(Appointments $scene, string $said, Reply|Closure ...$replies): FakeModel
    {
        $model = TradesmanTurns::ask($scene, $said, [...$replies, Reply::withText('Hotovo.')]);
        Turns::drainEvents();

        return $model;
    }

    /** Volání výpisu kalendáře na týden od pondělí 9. 11. 2026. */
    public static function listing(string $from = '2026-11-09', string $to = '2026-11-15'): Reply
    {
        return Reply::withToolCall(ListCalendarEntriesTool::NAME, ['from' => $from, 'to' => $to]);
    }

    /**
     * Záznamy paměti firmy v pořadí zápisu.
     *
     * @return list<ToolRecord>
     */
    public static function records(Company $company): array
    {
        return array_values(CompanyContext::run($company->id, fn () => ToolRecord::query()
            ->orderBy('created_at')->orderBy('reply_seq')->orderBy('tool_index')->orderBy('id')->get()->all()));
    }

    /** Systém prvního volání modelu tahu. */
    public static function system(FakeModel $model): string
    {
        return $model->prompts()[0]->system;
    }

    /** Je v systému prvního volání tahu blok paměti nástrojů? */
    public static function replayed(FakeModel $model): bool
    {
        return str_contains(self::system($model), ToolMemoryBlock::HEADER);
    }

    /**
     * Vstup a text výsledku posledního volání `$tool` z bloku paměti v systému promptu (pokračovací řádky bez
     * odsazení). Bez bloku nebo bez volání test spadne: odvozený fake pak nemá odkud id vzít.
     *
     * @return array{input: array<string, mixed>, result: string}
     */
    public static function remembered(Prompt $prompt, string $tool): array
    {
        $at = strpos($prompt->system, ToolMemoryBlock::HEADER);
        expect($at)->not->toBeFalse('V promptu není paměť nástrojů.');
        $indent = preg_quote(ToolMemoryBlock::INDENT, '~');
        preg_match_all('~^\[[^\]\n]+\] '.preg_quote($tool, '~').'(?: (\{.*\}))?\n→ (.*(?:\n'.$indent.'.*)*)~mu', substr($prompt->system, (int) $at), $found, PREG_SET_ORDER);
        expect($found)->not->toBe([], "V paměti není volání {$tool}.");
        $last = end($found);

        return [
            'input' => json_decode($last[1] === '' ? '{}' : $last[1], true, flags: JSON_THROW_ON_ERROR),
            'result' => str_replace("\n".ToolMemoryBlock::INDENT, "\n", $last[2]),
        ];
    }

    /**
     * Dřívější skončený tah nad rozhovorem řemeslníka scény v režimu `$mode` s podnětem `$trigger` a jedním záznamem
     * paměti `$tool` → `$result`. Čas tahu dá {@see Turns::startAt()} z {@see TimeTravel}. Vrátí id tahu.
     */
    public static function earlierTurn(Appointments $scene, string $mode, string $trigger, ?string $lastInputId, string $tool, string $result): string
    {
        $company = $scene->company->id;
        $turn = (string) Str::uuid7();
        CompanyContext::run($company, function () use ($company, $turn, $scene, $mode, $trigger, $lastInputId, $tool, $result): void {
            $db = DB::connection(Connections::LOG);
            $db->table('assistant_turns')->insert([
                'id' => $turn, 'company_id' => $company, 'mode' => $mode, 'subject_type' => ConversationTurnSubject::NAME,
                'subject_id' => $scene->workerId, 'trigger' => $trigger, 'last_input_id' => $lastInputId, 'agent_version' => 'test', 'state' => 'done',
            ]);
            $db->table('assistant_tool_records')->insert([
                'id' => (string) Str::uuid7(), 'company_id' => $company, 'turn_id' => $turn, 'subject_type' => ConversationTurnSubject::NAME,
                'subject_id' => $scene->workerId, 'mode' => $mode, 'reply_seq' => 1, 'tool_index' => 0, 'tool_name' => $tool,
                'input' => '{}', 'result' => $result, 'replay' => ToolRecord::REPLAY_FULL, 'created_at' => CarbonImmutable::now(),
            ]);
        }, Connections::LOG);

        return $turn;
    }

    /** Poslední vstup posledního tahu firmy (zpráva, na kterou tah odpověděl). */
    public static function lastInput(Company $company): string
    {
        $turns = Turns::all($company);

        return (string) end($turns)->last_input_id;
    }
}
