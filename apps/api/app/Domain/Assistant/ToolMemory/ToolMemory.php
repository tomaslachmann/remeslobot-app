<?php

namespace App\Domain\Assistant\ToolMemory;

use App\Domain\Ai\Prompt;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\ContextAnnotations;
use App\Domain\Assistant\Context\RecordPresentation;
use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Assistant\Internal\ToolCalls;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Paměť nástrojů (CONTEXT: Paměť nástrojů, #1660, rodič #1492): co nástroje vrátily v dřívějších tazích, dostane Bára
 * v dalším tahu jako data pod historií. Funguje pro každý nástroj bez práce na něm a jádro se podle režimu ani
 * nástroje nevětví: paměť má jen režim s rozhraním {@see RemembersToolResults}, délku říká jeho zásada.
 *
 * Zápis ({@see record()}) volá {@see ToolCalls} u volání, které brána pustila, před krokem s výsledkem; ukládá
 * čistý text výsledku (bez vybavené paměti a připomínek tahu), i chybu, která nese data. Nástroj na odpověď režimu
 * ani výsledek, který je součást odpovědi ({@see ToolOutcome::$partOfAnswer}, #1717), se neukládá, odpověď je v historii. Čtení ({@see for()}) volá {@see TurnContext} za popisem subjektu (vrstva 5,
 * za poslední hranicí cache). Tvrdá pravidla jsou tady, ne v zásadě: stejná firma (RLS), režim, subjekty a zákazníci
 * z dosahu režimu ({@see RemembersToolResults::toolMemoryReach()}, #1719: co je teď jeden rozhovor), jen tahy založené
 * před začátkem tohoto tahu a od chvíle, kdy subjekt patří týmž lidem ({@see RemembersToolResults::toolMemorySince()}, #1662). Obnovený tah kontext neskládá znovu, paměť se mu nezmění.
 *
 * Výsledek, který nástroj označil {@see ToolOutcome::inputOnly()} (dnes součty peněz u `get_total`), se přehraje jen
 * vstupem se značkou a výsledek se neuloží; u čekající karty se uloží jen věta s jejím id (adresa, ne text karty), blok ji vypíše za značkou. Paměť firmy maže {@see ToolMemoryErasure} („zapomeň“, #1663).
 *
 * Každý záznam nese, čeho se výsledek týká a v jaké verzi ({@see SnapshotVersions}, #1717); záznam, jehož záznam se od té doby
 * změnil jinou cestou, blok přehraje jako dřívější stav ({@see ToolMemoryBlock::STALE}).
 */
final readonly class ToolMemory
{
    /**
     * Uloží výsledek volání, které brána pustila. Obnovený tah volání provede znovu a zapíše ho na tentýž řádek (unikát
     * tahu, odpovědi a pořadí): paměť drží výsledek, který model skutečně dostal. Selhání zápisu tah nezastaví, nahlásí
     * se: paměť je pomůcka, pravdu drží kód při zápisu.
     */
    public function record(AssistantTurn $turn, TurnMode $mode, int $replySeq, int $index, ToolCall $call, ToolOutcome $outcome): void
    {
        if (! $mode instanceof RemembersToolResults || $call->name === $mode->answerTool() || $outcome->partOfAnswer) {
            return;
        }
        $replayed = [
            'input' => json_encode((object) $call->input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            // Co se nepřehraje, se nekopíruje: osobní údaje bez využití by tu zbytečně ležely 14 dní.
            'result' => $outcome->replaysInputOnly ? self::cardAddress($outcome) : $outcome->text,
            'is_error' => $outcome->isError,
            'created_at' => CarbonImmutable::now(),
        ];

        $replayed['about'] = self::about($turn, $outcome);
        try {
            CompanyContext::run($turn->companyId, fn () => DB::connection(Connections::LOG)->table('assistant_tool_records')->upsert([[
                'id' => (string) Str::uuid7(),
                'company_id' => $turn->companyId,
                'turn_id' => $turn->id,
                'subject_type' => $turn->subjectType,
                'subject_id' => $turn->subjectId,
                'mode' => $turn->mode->value,
                'scope_person_id' => $mode->scope($turn)->person(null),
                'reply_seq' => $replySeq,
                'tool_index' => $index,
                'tool_name' => $call->name,
                'replay' => $outcome->replaysInputOnly ? ToolRecord::REPLAY_INPUT_ONLY : ToolRecord::REPLAY_FULL,
                ...$replayed,
            ]], ['turn_id', 'reply_seq', 'tool_index'], array_keys($replayed)), Connections::LOG);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Čeho se výsledek týká a v jaké verzi ({@see SnapshotVersions::of()}) jako JSON, nebo `null`: výsledek bez agregátu,
     * nebo selhalo čtení logu. Selhání se nahlásí a záznam se uloží bez verze, přehraje se tedy jako před #1717.
     *
     * TODO(#1717): verze se čte až po doběhnutí nástroje. Změna záznamu mezi jeho čtením v nástroji a tímhle zápisem
     * dostane už novou verzi a snímek nezastará (u nástrojů s voláním modelu jde o sekundy); správně se verze čte před během.
     */
    private static function about(AssistantTurn $turn, ToolOutcome $outcome): ?string
    {
        try {
            $about = CompanyContext::run($turn->companyId, fn (): array => SnapshotVersions::of($outcome));

            return $about === [] ? null : json_encode($about, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Co se z nepřehrávaného výsledku uloží: jen věta s id čekající karty, je-li (adresa, ne text karty, #1714), jinak nic.
     */
    private static function cardAddress(ToolOutcome $outcome): string
    {
        return $outcome->waitingCardId === null ? '' : sprintf(ToolOutcome::CARD_ID, $outcome->waitingCardId);
    }

    /**
     * Od kdy se výsledky nástrojů tahu `$turn` přehrávají (nejdřív jeho režim: stáří z `maxAgeHours` a vazba
     * `toolMemorySince()`), nebo `null`, když režim paměť nemá. Starší věci Bára z paměti nevyčte.
     */
    public function replayStart(AssistantTurn $turn): ?CarbonImmutable
    {
        $mode = app(TurnModes::class)->of($turn->mode);

        return $mode instanceof RemembersToolResults ? self::windowOf($turn, $mode, $mode->toolMemory()) : null;
    }

    /** Nejdelší výsledek (znaků), který paměť režimu tahu `$turn` přehraje; režim bez paměti mez nemá. */
    public function replayLimit(AssistantTurn $turn): int
    {
        $mode = app(TurnModes::class)->of($turn->mode);

        return $mode instanceof RemembersToolResults ? $mode->toolMemory()->resultChars : PHP_INT_MAX;
    }

    private static function windowOf(AssistantTurn $turn, RemembersToolResults $mode, ToolMemoryPolicy $policy): CarbonImmutable
    {
        $aged = $turn->startedAt->subHours($policy->maxAgeHours);

        return max($aged, $mode->toolMemorySince($turn) ?? $aged);
    }

    /**
     * Blok paměti pro tah `$turn` ({@see ToolMemoryBlock}), nebo `null`, když režim paměť nemá nebo není co přehrát.
     * Čte ve firmě tahu z `CompanyContext::run()` volajícího.
     */
    public function for(AssistantTurn $turn, TurnMode $mode): ?ToolMemoryBlock
    {
        if (! $mode instanceof RemembersToolResults) {
            return null;
        }
        $records = $this->records($turn, $mode);

        return ToolMemoryBlock::of($records, $mode->toolMemory(), TurnClock::timezone(), SnapshotVersions::changed($records));
    }

    /**
     * Záznamy paměti, o které se smí opřít částka v odpovědi tahu `$turn` (#1717, zakladatel 24. 12. 2026: „Ano,
     * i z dřívějšího tahu (Doporučeno)“): rozhovor `$prompt` je nesl celé a beze značky dřívějšího stavu
     * ({@see ContextAnnotations}), nejsou chyba, nesou, čeho se týkají a v jaké verzi, a ten záznam se dodnes
     * nezměnil ({@see SnapshotVersions::changed()}). Záznam bez verze se nikdy nezastará, proto oporou není: nástroj,
     * který neříká, čeho se jeho výsledek týká ({@see ToolOutcome::touching()}), dává oporu jen v tahu, kdy běžel.
     * Záznam, který mezitím někdo smazal („zapomeň“) nebo který po začátku tahu přepsalo obnovené volání, tu není.
     * Režim bez paměti nemá nic. Čte ve firmě tahu z `CompanyContext::run()` volajícího; text výsledku nečte.
     *
     * @return list<ToolRecord> od nejstaršího
     */
    public function unchangedIn(AssistantTurn $turn, Prompt $prompt): array
    {
        $mode = app(TurnModes::class)->of($turn->mode);
        if (! $mode instanceof RemembersToolResults) {
            return [];
        }
        $ids = [];
        foreach (ContextAnnotations::from($prompt)?->toolMemory ?? [] as $presented) {
            if ($presented->shown === RecordPresentation::Full) {
                $ids[] = $presented->id;
            }
        }
        if ($ids === []) {
            return [];
        }
        $records = $this->records($turn, $mode, $ids);
        $changed = SnapshotVersions::changed($records);

        return array_values(array_filter($records, fn (ToolRecord $record): bool => ! $record->is_error
            && ($record->about ?? []) !== []
            && ! isset($changed[$record->id])));
    }

    /**
     * Záznamy paměti, které tah `$turn` v režimu `$mode` přehrává, od nejstaršího (tvrdá pravidla viz třída).
     *
     * @param  list<string>|null  $ids  při kontrole výběr určil uložený prompt, okno zpráv už nehledáme
     * @return list<ToolRecord>
     */
    private function records(AssistantTurn $turn, TurnMode&RemembersToolResults $mode, ?array $ids = null): array
    {
        $policy = $mode->toolMemory();
        $reach = $mode->toolMemoryReach($turn);
        $earlier = fn () => DB::table('assistant_turns as t')
            ->where('t.subject_type', $turn->subjectType)
            ->whereIn('t.subject_id', $reach->subjectIds)
            ->where('t.mode', $turn->mode->value)
            ->where('t.id', '<>', $turn->id)
            ->where('t.created_at', '<', self::instant($turn->startedAt))
            ->where('t.created_at', '>=', self::instant(self::windowOf($turn, $mode, $policy)));
        $from = $ids === null ? $this->windowStart($earlier(), $turn, $mode, $policy) : null;
        $records = ToolRecord::query()
            ->select('assistant_tool_records.*')
            ->when($ids !== null, fn ($query) => $query->whereIn('assistant_tool_records.id', $ids)
                // Přepsaný řádek má pod stejným ID jiný výsledek, než prompt nesl; pozná se podle času zápisu.
                ->where('assistant_tool_records.created_at', '<=', self::instant($turn->startedAt)))
            ->joinSub($earlier()->select('t.id', 't.created_at')->when($from !== null, fn ($turns) => $turns->where('t.created_at', '>=', $from)), 't', 't.id', '=', 'assistant_tool_records.turn_id')
            ->where('assistant_tool_records.subject_type', $turn->subjectType)
            ->whereIn('assistant_tool_records.subject_id', $reach->subjectIds)
            ->where('assistant_tool_records.mode', $turn->mode->value)
            ->where(fn ($people) => $people->whereIn('assistant_tool_records.scope_person_id', $reach->personIds)
                ->orWhere(fn ($none) => $none->whereNull('assistant_tool_records.scope_person_id')->whereIn('assistant_tool_records.subject_id', $reach->withoutPerson)))
            ->where('assistant_tool_records.created_at', '>=', self::instant($turn->startedAt->subHours($policy->maxAgeHours)))
            ->orderBy('t.created_at')->orderBy('t.id')->orderBy('reply_seq')->orderBy('tool_index')
            ->get()->all();

        return array_values($records);
    }

    /**
     * Čas pro vazbu dotazu s mikrosekundami a pásmem. Výchozí formát vazby (`Y-m-d H:i:s`) obojí zahodí a hranice by se
     * posunula: tah ze stejné vteřiny by se ztratil nebo prošel (#1662).
     */
    private static function instant(?CarbonImmutable $time): ?string
    {
        return $time?->format('Y-m-d H:i:s.uP');
    }

    /**
     * Začátek okna „posledních N zpráv“ (rozhodnutí zakladatele 27. 11. 2026): první pokus tahu, který začala N-tá
     * nejnovější zpráva člověka, tedy tah s podnětem, ze kterého režim začíná ({@see TurnMode::startsFrom()}).
     * Pokusy o tutéž zprávu (stejný poslední vstup) jsou jedna zpráva; dřívější pokusy o zprávu tohoto tahu se
     * nepočítají, tah na ni odpovídá. Tahy z jiného podnětu (událost, karta) okno neukrajují, ale jejich výsledky se
     * přehrají, když jsou v okně. Méně zpráv = bez začátku.
     */
    private function windowStart(Builder $turns, AssistantTurn $turn, TurnMode $mode, ToolMemoryPolicy $policy): ?string
    {
        /** @var list<string> $messages */
        $messages = $turns->where('t.trigger', $mode->startsFrom())
            ->when($turn->lastInputId !== null, fn (Builder $same) => $same->where('t.last_input_id', '<>', $turn->lastInputId))
            ->groupBy('t.last_input_id')
            ->selectRaw('min(t.created_at) as first_attempt')
            ->orderByDesc('first_attempt')
            ->limit($policy->turns)
            ->pluck('first_attempt')->all();

        return $messages[$policy->turns - 1] ?? null;
    }
}
