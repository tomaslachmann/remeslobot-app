<?php

namespace App\Domain\Drawer\Sections\StepLog;

use App\Domain\Assistant\Thinking\ThinkingLog;
use App\Domain\Company\Company;
use App\Domain\Conversation\Conversation;
use App\Domain\Costs\Cost;
use App\Domain\Drawer\Sections\StepLog\Silence\SilentDays;
use App\Domain\Drawer\Sections\StepLog\Silence\SilentDaysPage;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Rooms\Outbound\Actions\UndoMessage;
use App\Domain\Rooms\Outbound\UndoDeadline;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rules\RuleVersion;
use App\Domain\Steps\AssistantStep;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;
use App\Domain\Steps\Undo\StepUndos;
use App\Support\Time\LocalDate;
use Illuminate\Database\Eloquent\Builder;
use UnexpectedValueException;

/**
 * Čtení deníku pro přihrádku Co udělala Bára (#291, CONTEXT: Deník): kroky parťáka od nejnovějšího.
 * Čtenář vidí jen kroky ze svého rozhovoru, stejně jako v přihrádce Dny ({@see Conversation::ownSteps()};
 * rozhodnutí manažera k PR #971); kolega ani majitel kroky z cizího rozhovoru nevidí.
 *
 * Vrátit jde jen zprávu, která k zákazníkovi ještě neodešla: řádek nese konec okna na vrácení
 * z {@see UndoDeadline} a vrací se tímtéž příkazem jako v místnosti ({@see UndoMessage}, #464),
 * který hranici hlídá sám. Krok bez zprávy jde vrátit podle registru {@see StepUndos} (#1549, kroky nákladu).
 */
final readonly class StepLog
{
    public function __construct(
        private Steps $steps,
        private Conversation $conversation,
        private Proposals $proposals,
        private UndoDeadline $undo,
        private StepUndos $undos,
        private ThinkingLog $thinking,
        private SilentDays $silentDays,
    ) {}

    /**
     * Nejvýš `$limit` kroků druhu `$kind` (bez něj všech) před krokem `$before`, od nejnovějšího.
     * Kurzor, který není krok firmy, vrátí prázdnou stránku.
     */
    public function page(?StepKind $kind, int $limit, ?string $before): StepLogPage
    {
        $steps = $this->visible($kind);
        $count = (clone $steps)->count();

        if ($before !== null) {
            $steps->whereRaw('(assistant_steps.created_at, assistant_steps.id) < (select before_step.created_at, before_step.id from assistant_steps before_step where before_step.id = ?)', [$before]);
        }
        $found = array_values($steps->orderByDesc('created_at')->orderByDesc('id')->limit($limit + 1)->get()->all());
        $shown = array_slice($found, 0, $limit);

        return new StepLogPage($this->entries($shown), $count, count($found) > $limit ? $shown[$limit - 1]->id : null, $this->days($kind, $shown));
    }

    /**
     * Kolik kroků druhu `$kind` má celkem každý den firmy, který je na stránce, od nejnovějšího: i ty
     * na jiných stránkách. Den je den firmy v jejím pásmu, kdy krok vznikl (`local_date`), jako dnešek
     * šuplíku a dny v přihrádce Dny.
     *
     * @param  list<AssistantStep>  $steps
     * @return array<string, int>
     */
    private function days(?StepKind $kind, array $steps): array
    {
        $dates = array_values(array_unique(array_map(fn (AssistantStep $step) => $step->local_date, $steps)));
        if ($dates === []) {
            return [];
        }
        $days = [];
        foreach ($this->visible($kind)->whereIn('local_date', $dates)->selectRaw('local_date, count(*) as steps')->groupBy('local_date')->orderByDesc('local_date')->get() as $day) {
            $count = $day->getAttribute('steps');
            $days[$day->local_date] = is_numeric($count) ? (int) $count : throw new UnexpectedValueException("Den {$day->local_date} bez počtu kroků.");
        }

        return $days;
    }

    /** Krok `$id`, jak ho čtenář vidí v deníku; `null`, když ho nevidí (krok jiné firmy, cizího rozhovoru, neexistující). */
    public function entry(string $id): ?StepLogEntry
    {
        $step = $this->visible(null)->whereKey($id)->first();

        return $step === null ? null : $this->entries([$step])[0];
    }

    /** Dny, kdy Bára zvažovala, před dnem `$before`: mlčení složené za den ({@see SilentDays}, #197). */
    public function silence(int $limit, ?LocalDate $before): SilentDaysPage
    {
        return $this->silentDays->page($limit, $before);
    }

    /** Kolik kroků v deníku čtenář vidí (dlaždice přihrádky). */
    public function count(): int
    {
        return $this->visible(null)->count();
    }

    /** @return Builder<AssistantStep> */
    private function visible(?StepKind $kind): Builder
    {
        return $this->conversation->ownSteps($this->steps->log($kind));
    }

    /**
     * Návrhy, zprávy, místnosti i lidé se čtou najednou pro celou stránku. Místnost kroku je místnost jeho zprávy,
     * jinak jeho návrhu, jinak ta z jeho výsledku.
     *
     * @param  list<AssistantStep>  $steps
     * @return list<StepLogEntry>
     */
    private function entries(array $steps): array
    {
        $proposalIds = array_values(array_unique(array_filter(array_map(fn (AssistantStep $step) => $step->proposal_id, $steps))));
        $proposals = $proposalIds === [] ? [] : Proposal::query()->whereIn('id', $proposalIds)->get()->keyBy('id')->all();
        $proposalRooms = $this->proposals->customerRoomsOf(array_values($proposals));

        $messages = $this->messages($steps);
        $rooms = RoomCustomer::ofRooms(array_values(array_unique([
            ...array_map(fn (RoomMessage $message) => $message->room_id, $messages),
            ...array_filter(array_map(fn (AssistantStep $step) => self::stepRoom($step), $steps)),
        ])));
        $timezone = Company::current()->timezone->name;
        $costs = $this->costs($steps);
        $undoable = $this->undos->undoable($steps);
        $thoughts = $this->thinking->ofTurns(array_values(array_unique(array_filter(array_map(fn (AssistantStep $step) => $step->turn_id, $steps)))));
        $agreements = $this->agreements(array_values($proposals));

        return array_map(function (AssistantStep $step) use ($proposals, $proposalRooms, $messages, $rooms, $timezone, $costs, $undoable, $thoughts, $agreements): StepLogEntry {
            $proposal = $proposals[$step->proposal_id ?? ''] ?? null;
            $message = $messages[$step->id] ?? null;
            $room = ($message === null ? null : $rooms[$message->room_id] ?? null) ?? $proposalRooms[$step->proposal_id ?? ''] ?? $rooms[self::stepRoom($step) ?? ''] ?? null;

            return new StepLogEntry($step, $step->created_at->setTimezone($timezone), $proposal, $message, $room['room_id'] ?? null, $room['customer'] ?? null, $message === null ? null : $this->undo->of($message), $undoable[$step->id], $costs[is_string($step->result['cost_id'] ?? null) ? $step->result['cost_id'] : ''] ?? null, $thoughts[$step->turn_id ?? ''] ?? null, $agreements[$proposal->rule_version_id ?? ''] ?? null);
        }, $steps);
    }

    /**
     * Dohody, podle kterých vznikly návrhy `$proposals` (`rule_version_id`, #1219), jedním dotazem podle ID verze.
     *
     * @param  list<Proposal>  $proposals
     * @return array<string, RuleVersion>
     */
    private function agreements(array $proposals): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn (Proposal $proposal) => $proposal->rule_version_id, $proposals))));

        $agreements = [];
        foreach ($ids === [] ? [] : RuleVersion::query()->whereIn('id', $ids)->get(['id', 'rule_id', 'canonical_sentence']) as $version) {
            $agreements[$version->id] = $version;
        }

        return $agreements;
    }

    /**
     * Náklady kroků stránky (`result.cost_id`) jedním dotazem i se zakázkou, podle ID nákladu. Zrušený náklad je mezi nimi.
     *
     * @param  list<AssistantStep>  $steps
     * @return array<string, Cost>
     */
    private function costs(array $steps): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn (AssistantStep $step) => $step->result['cost_id'] ?? null, $steps), is_string(...))));

        $costs = [];
        foreach ($ids === [] ? [] : Cost::query()->with('job:id,title')->whereIn('id', $ids)->get(['id', 'job_id', 'description', 'unclear_fields', 'cancelled_at']) as $cost) {
            $costs[$cost->id] = $cost;
        }

        return $costs;
    }

    /**
     * Místnost, kterou krok nese ve výsledku (`room_id`) bez zprávy i návrhu: třeba zapnutí zákazu kontaktu (#1038).
     * Místnost se pak čte jako u zprávy, aktuální i po sloučení.
     */
    private static function stepRoom(AssistantStep $step): ?string
    {
        $room = $step->result['room_id'] ?? null;

        return is_string($room) ? $room : null;
    }

    /**
     * Zpráva zákazníkovi, kterou krok nese, podle ID kroku. Krok zprávy a krok schválené odpovědi,
     * který už doplnil deník zpráv, ji mají ve výsledku (`message_id`). Krok, který provedl příkaz
     * návrhu, ji jinak najde podle návrhu (`room_messages.proposal_id`): deník zpráv ho doplní až se
     * změnou stavu, ale vrátit jde zpráva hned po zařazení.
     *
     * @param  list<AssistantStep>  $steps
     * @return array<string, RoomMessage>
     */
    private function messages(array $steps): array
    {
        $byId = [];
        $byProposal = [];
        foreach ($steps as $step) {
            $id = $step->result['message_id'] ?? null;
            if (is_string($id)) {
                $byId[$step->id] = $id;
            } elseif ($step->deferred_command !== null && $step->proposal_id !== null) {
                $byProposal[$step->id] = $step->proposal_id;
            }
        }
        if ($byId === [] && $byProposal === []) {
            return [];
        }
        // Návrh má nejvýš jednu zprávu: `proposal_id` zapisuje jen schválená odpověď s klíčem
        // `proposal:{id}:command` (unikátní ve firmě) a znovuposlání mění tutéž zprávu.
        $found = RoomMessage::query()->where(fn (Builder $messages) => $messages->whereIn('id', array_values($byId))->orWhereIn('proposal_id', array_values($byProposal)))->get();
        $ofId = $found->keyBy('id')->all();
        $ofProposal = $found->whereNotNull('proposal_id')->keyBy('proposal_id')->all();

        return array_filter([
            ...array_map(fn (string $id) => $ofId[$id] ?? null, $byId),
            ...array_map(fn (string $proposalId) => $ofProposal[$proposalId] ?? null, $byProposal),
        ]);
    }
}
