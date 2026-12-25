<?php

namespace Tests\Support\Assistant;

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Context\ContextAnnotations;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\ToolMemory\ToolRecord;
use App\Domain\Assistant\Tools\ListCalendarEntries\ListCalendarEntriesTool;
use App\Domain\Company\Company;
use App\Domain\Rooms\ReceivedMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Rooms;

/**
 * Paměť nástrojů v testech (#1660, #1662): tah řemeslníka a zákazníka, čtení uložených záznamů, odvozený fake (id z bloku v promptu)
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

    /** Rozhovor tahu s blokem paměti `$block` a jeho anotacemi, jak ho skládá kontext tahu. */
    public static function promptWith(?ToolMemoryBlock $block): Prompt
    {
        return new Prompt(
            system: "Rozhovor.\n\n".$block?->text,
            messages: [Message::user('{}')],
            purpose: Prompt::PURPOSE_TURN,
            annotations: (new ContextAnnotations($block->records ?? []))->encode(),
        );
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
     * Zákazník z čísla `$phone` napíše SMS `$said` a proběhne tah zákazníka nad jeho místností, ve kterém model odpoví
     * `$replies`; bez odpovědi zákazníkovi tah skončí zálohou předání. Vrátí model tahu.
     */
    public static function customerSays(Company $company, string $phone, string $said, Reply|Closure ...$replies): FakeModel
    {
        return self::customerWrites($company, Rooms::sms($company, $phone, $said), ...$replies);
    }

    /** Tah zákazníka nad místností přijaté zprávy `$received` (i bez čísla), jako {@see customerSays()}. */
    public static function customerWrites(Company $company, ReceivedMessage $received, Reply|Closure ...$replies): FakeModel
    {
        $room = (string) $received->roomId;
        $model = FakeModel::swap([...$replies, Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);
        Turns::run($company, $room);
        Turns::drainEvents();

        return $model;
    }

    /**
     * Dřívější skončený tah ({@see Turns::finished()}) nad rozhovorem řemeslníka scény v režimu `$mode` s podnětem
     * `$trigger`, odpovědí na zprávu `$lastInputId` (výchozí je nová) a jedním záznamem paměti `$tool` → `$result`.
     * Čas tahu dá {@see Turns::startAt()} z {@see TimeTravel}. Vrátí id tahu.
     */
    public static function earlierTurn(Appointments $scene, AssistantMode $mode, string $trigger, ?string $lastInputId, string $tool, string $result): string
    {
        return self::recordedTurn($scene->company, $mode, ConversationTurnSubject::NAME, $scene->workerId, null, $tool, $result, $trigger, $lastInputId);
    }

    /**
     * Dřívější skončený tah v režimu `$mode` nad subjektem `$subjectType`/`$subjectId` s jedním záznamem paměti `$tool` →
     * `$result` pod zákazníkem tahu `$scopePersonId`, zapsaný přímo v databázi. Čas tahu i záznamu dá {@see TimeTravel}.
     */
    public static function recordedTurn(Company $company, AssistantMode $mode, string $subjectType, string $subjectId, ?string $scopePersonId, string $tool, string $result, string $trigger = 'message', ?string $lastInputId = null): string
    {
        $turn = Turns::finished($company, $mode, $subjectId, $subjectType, $trigger, $lastInputId);
        CompanyContext::run($company->id, fn () => DB::connection(Connections::LOG)->table('assistant_tool_records')->insert([
            'id' => (string) Str::uuid7(), 'company_id' => $company->id, 'turn_id' => $turn, 'subject_type' => $subjectType,
            'subject_id' => $subjectId, 'mode' => $mode->value, 'scope_person_id' => $scopePersonId, 'reply_seq' => 1, 'tool_index' => 0,
            'tool_name' => $tool, 'input' => '{}', 'result' => $result, 'replay' => ToolRecord::REPLAY_FULL, 'created_at' => CarbonImmutable::now(),
        ]), Connections::LOG);

        return $turn;
    }
}
