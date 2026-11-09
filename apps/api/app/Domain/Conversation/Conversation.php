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
use App\Domain\Conversation\Things\Things;
use App\Domain\Proposals\Proposals;
use App\Support\Tenancy\UserContext;
use App\Support\Time\LocalDate;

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

        return new ConversationPage($this->day($date), $this->foldedBefore($date), $changes, $changes === null ? null : $this->sentence->say($changes, $today), $this->proposals->replacementsOn($date));
    }

    /**
     * Poslední den před `$date`, kdy v rozhovoru byla nějaká věc ({@see Things}), složený do
     * jednoho řádku; `null`, když žádný takový není (zakladatel 4. 11. 2026 v #220: prázdný
     * včerejšek nahradí poslední den, kdy něco bylo).
     */
    public function foldedBefore(LocalDate $date): ?FoldedDay
    {
        $things = $this->things->only(ConversationEntry::query()->where('user_id', UserContext::active()));
        $last = (clone $things)->where('local_date', '<', (string) $date)->max('local_date');
        if (! is_string($last)) {
            return null;
        }

        return new FoldedDay(LocalDate::fromString($last), $things->where('local_date', $last)->count());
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
}
