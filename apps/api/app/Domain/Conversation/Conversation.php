<?php

namespace App\Domain\Conversation;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Conversation\Actions\AppendEntry;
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
    public function __construct(private Actions $actions) {}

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

    /** Dnešek firmy z kontextu: den, na který se píší nové záznamy. */
    public function today(): LocalDate
    {
        return Company::current()->timezone->localDate(now());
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
