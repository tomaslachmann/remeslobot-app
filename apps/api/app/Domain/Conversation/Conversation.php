<?php

namespace App\Domain\Conversation;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Conversation\Actions\AppendEntry;
use App\Domain\Conversation\Actions\AttachEntryThinking;
use App\Domain\Conversation\Actions\MarkSeen;
use App\Domain\Conversation\Changes\ChangeSentence;
use App\Domain\Conversation\Changes\ChangesSinceSeen;
use App\Domain\Conversation\Days\FoldedDay;
use App\Domain\Conversation\Header\ActiveAbsence;
use App\Domain\Conversation\Things\Things;
use App\Domain\Proposals\Proposals;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\UserContext;
use App\Support\Time\LocalDate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use UnexpectedValueException;

/**
 * Rozhovor řemeslníka s parťákem (CONTEXT: Rozhovor): jediný vstup pro zápis a čtení jeho
 * záznamů. Každý člen firmy má vlastní rozhovor; zapisuje se i čte v kontextu firmy
 * a v `UserContext` uživatele, jemuž rozhovor patří (RLS `company_user_owner`), také když
 * píše parťák (#219) nebo systém.
 */
final readonly class Conversation
{
    public function __construct(
        private Actions $actions,
        private Things $things,
        private ChangesSinceSeen $changes,
        private ChangeSentence $sentence,
        private Proposals $proposals,
        private ActiveAbsence $absence,
    ) {}

    /**
     * Připíše záznam. Klíč idempotence je ID záznamu, které smí vygenerovat telefon (ADR 0043):
     * opakovaný požadavek vrátí uložený výsledek a druhý záznam nevznikne. Stejné ID s jiným
     * obsahem je odmítnutí `entry_id_taken`.
     *
     * @throws Rejection
     */
    public function append(Actor $actor, AppendEntry $entry): Result
    {
        try {
            return $this->actions->run($actor, $entry, 'conversation_entry:'.strtolower($entry->entryId));
        } catch (IdempotencyKeyConflict) {
            throw new Rejection('entry_id_taken', 'Záznam s tímto ID už existuje.');
        }
    }

    /**
     * Připíše záznam, který do rozhovoru `$entry->userId` dává konzument události (návrh, krok), v kontextu
     * toho uživatele. Odmítnutí (uživatel mezitím přestal být členem) nesmí zastavit události firmy: záznam
     * jen chybí a odmítnutí se zapíše do logu s `$context`.
     *
     * @param  array<string, string>  $context  co záznam nese (ID návrhu, kroku), pro log
     */
    public function appendFromEvent(Actor $actor, AppendEntry $entry, array $context): void
    {
        $refusal = $this->refusalOf($actor, $entry);
        if ($refusal !== null) {
            Log::warning('Záznam nejde připsat do rozhovoru.', [...$context, 'reason' => $refusal->getMessage()]);
        }
    }

    /** Připíše záznam do rozhovoru `$entry->userId` v jeho kontextu; vrátí odmítnutí, nebo `null`, když je zapsaný. */
    public function refusalOf(Actor $actor, AppendEntry $entry): ?Rejection
    {
        try {
            $result = UserContext::run($entry->userId, fn () => $this->append($actor, $entry));
        } catch (Rejection $e) {
            return $e;
        }

        return $result->ok() ? null : new Rejection($result->rejectionCode('entry_refused'), $result->reason ?? '');
    }

    /**
     * Doplní přemýšlení k zapsanému záznamu. Klíč idempotence je ID záznamu: obnovený tah ho
     * nezapíše podruhé a jiné přemýšlení u téhož záznamu je odmítnutí `entry_thinking_taken`.
     *
     * @throws Rejection
     */
    public function attachThinking(Actor $actor, AttachEntryThinking $thinking): Result
    {
        try {
            return $this->actions->run($actor, $thinking, 'conversation_entry_thinking:'.strtolower($thinking->entryId));
        } catch (IdempotencyKeyConflict) {
            throw new Rejection('entry_thinking_taken', 'Záznam už má jiné přemýšlení.');
        }
    }

    /**
     * Řemeslník viděl svůj rozhovor po záznam `$seq` (CONTEXT: Minule); posouvá se jen dopředu.
     * `$idempotencyKey` je klíč požadavku z telefonu (#414).
     */
    public function markSeen(Actor $actor, int $seq, ?string $idempotencyKey = null): Result
    {
        return $this->actions->run($actor, new MarkSeen(UserContext::active(), $seq), $idempotencyKey);
    }

    /** Dnešek firmy z kontextu: den, na který se píší nové záznamy. */
    public function today(): LocalDate
    {
        return Company::current()->today();
    }

    /**
     * Den rozhovoru uživatele z kontextu, jak ho řemeslník otevře: záznamy dne, nad nimi poslední
     * dřívější den s věcmi složený do řádku, u dneška firmy věta o změnách a otázky, které ten den nahradily jinou ({@see ConversationPage}).
     * Bez `$date` je to dnešek firmy; dnešek se počítá jednou, aby stránka i věta mluvily o témže dni.
     */
    public function page(?LocalDate $date = null): ConversationPage
    {
        $today = $this->today();
        $date ??= $today;
        $changes = $date->compare($today) === 0 ? $this->changes->find($today) : null;

        return new ConversationPage($this->day($date), $this->foldedBefore($date), $changes, $changes === null ? null : $this->sentence->say($changes, $today), $this->proposals->replacementsOn($date), $this->proposals->decidedOn($date, UserContext::active()), $this->absence->current($today));
    }

    /**
     * Poslední den před `$date`, kdy v rozhovoru byla nějaká věc ({@see Things}), složený do
     * jednoho řádku; `null`, když žádný takový není (zakladatel 4. 11. 2026 v #220: prázdný
     * včerejšek nahradí poslední den, kdy něco bylo).
     */
    public function foldedBefore(LocalDate $date): ?FoldedDay
    {
        return $this->recentFolded(1, $date)[0] ?? null;
    }

    /**
     * Nejvýš `$limit` dnů s věcmi ({@see Things}) před `$before` (bez něj od nejnovějšího), každý
     * složený do jednoho řádku, od nejnovějšího: jeden dotaz nad celým rozhovorem uživatele z kontextu.
     * Dny bez věci se přeskočí.
     *
     * @return list<FoldedDay>
     */
    public function recentFolded(int $limit, ?LocalDate $before = null): array
    {
        $days = $this->ownThings();
        if ($before !== null) {
            $days->where('local_date', '<', (string) $before);
        }

        return array_values($days->selectRaw('local_date, count(*) as things')->groupBy('local_date')->orderByDesc('local_date')->limit($limit)->get()
            ->map(function (ConversationEntry $row): FoldedDay {
                $things = $row->getAttribute('things');

                return new FoldedDay(LocalDate::fromString($row->local_date), is_numeric($things) ? (int) $things : throw new UnexpectedValueException("Den {$row->local_date} bez počtu věcí."));
            })->all());
    }

    /** Kolik dnů má v rozhovoru uživatele z kontextu aspoň jednu věc. */
    public function foldedCount(): int
    {
        return $this->ownThings()->distinct()->count('local_date');
    }

    /**
     * Zúží kroky deníku `$steps` na ty z rozhovoru uživatele z kontextu: kroky, na které ukazuje nějaký
     * jeho záznam (druh `step_ref`, třeba krok zprávy, kterou Bára poslala sama), a kroky návrhů, na které
     * ukazuje (odkaz na návrh nebo výsledek karty), obojí z kteréhokoli dne. Jediné pravidlo, kdo jaký krok
     * vidí (přihrádky Dny i Co udělala Bára); kroky ostatních členů firmy ani kroky bez místa v rozhovoru neprojdou.
     *
     * Firemní pohled pro majitele zatím není (rozhodnutí manažera v #291); kroky z cizího rozhovoru
     * neuvidí ani majitel.
     *
     * @param  Builder<AssistantStep>  $steps
     * @return Builder<AssistantStep>
     */
    public function ownSteps(Builder $steps): Builder
    {
        $entries = fn (string $column) => ConversationEntry::query()->where('user_id', UserContext::active())->whereNotNull($column)->select($column);

        return $steps->where(fn (Builder $own) => $own->whereIn($own->qualifyColumn('id'), $entries('step_id'))
            ->orWhereIn($own->qualifyColumn('proposal_id'), $entries('proposal_id')));
    }

    /** Den `$date` složený do jednoho řádku; den bez věcí má `things` nula. */
    public function folded(LocalDate $date): FoldedDay
    {
        return new FoldedDay($date, $this->ownThings()->where('local_date', (string) $date)->count());
    }

    /** Poslední záznam druhu `$kind` z tahu `$turnId` v rozhovoru uživatele z kontextu; `null`, když takový není. */
    public function lastOfTurn(string $turnId, string $kind): ?ConversationEntry
    {
        return ConversationEntry::query()->where('user_id', UserContext::active())->where('turn_id', $turnId)->where('kind', $kind)->orderByDesc('seq')->first();
    }

    /** Záznamy jednoho dne rozhovoru uživatele z kontextu, v pořadí rozhovoru (den je stránka). */
    public function day(LocalDate $date): ConversationDay
    {
        return new ConversationDay($date, array_values(ConversationEntry::query()->where('user_id', UserContext::active())
            ->where('local_date', (string) $date)->orderBy('seq')->get()->all()));
    }

    /**
     * Nejvýš `$limit` nejstarších záznamů rozhovoru uživatele z kontextu po pořadí `$afterSeq`,
     * napříč dny: dočtení po výpadku spojení nebo streamu. Zbytek vezme další čtení po posledním.
     */
    public function after(int $afterSeq, int $limit): EntriesAfter
    {
        return new EntriesAfter(array_values(ConversationEntry::query()->where('user_id', UserContext::active())
            ->where('seq', '>', $afterSeq)->orderBy('seq')->limit($limit)->get()->all()));
    }

    /**
     * Věci ({@see Things}) v rozhovoru uživatele z kontextu: základ složených dnů.
     *
     * @return Builder<ConversationEntry>
     */
    private function ownThings(): Builder
    {
        return $this->things->only(ConversationEntry::query()->where('user_id', UserContext::active()));
    }
}
