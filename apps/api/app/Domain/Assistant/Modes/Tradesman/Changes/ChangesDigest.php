<?php

namespace App\Domain\Assistant\Modes\Tradesman\Changes;

use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Subjects\Conversation\EntryDigest;
use App\Domain\Company\Company;
use App\Domain\Conversation\Changes\ChangesSince;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Proposals\Proposal;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

/**
 * Změny od Minule jako data pro model, který skládá větu o změnách (#461): odkdy (dnešek a den,
 * kdy řemeslník rozhovor viděl), poslední věci se vším, co z nich řemeslník vidí (text, blok se
 * sloty, návrh s obsahem), a čekající návrhy, k tomu celé počty. Čte ve firmě a v rozhovoru
 * uživatele z kontextu volajícího.
 */
final readonly class ChangesDigest
{
    public function __construct(private EntryDigest $entries) {}

    /** @return array<string, mixed> */
    public function of(ChangesSince $changes, LocalDate $today): array
    {
        $timezone = Company::current()->timezone->name;
        $now = CarbonImmutable::now($timezone);
        $referenced = array_values(array_filter(array_map(fn (ConversationEntry $entry) => $entry->proposal_id, $changes->entries)));
        $proposals = [];
        foreach ($referenced === [] ? [] : Proposal::query()->whereKey($referenced)->get() as $proposal) {
            $proposals[$proposal->id] = $proposal;
        }

        return [
            'today' => (string) $today,
            'today_weekday' => ConversationTurnSubject::weekday(self::day($today, $timezone)),
            'now' => $now->format(DATE_ATOM),
            'seen_on' => $changes->seenOn === null ? null : (string) $changes->seenOn,
            'seen_weekday' => $changes->seenOn === null ? null : ConversationTurnSubject::weekday(self::day($changes->seenOn, $timezone)),
            'changes_total' => $changes->things,
            'changes' => array_map(fn (ConversationEntry $entry) => $this->entries->full(
                $entry, $timezone, $proposals[$entry->proposal_id ?? ''] ?? null,
            ), $changes->entries),
            'waiting_total' => $changes->waiting,
            'waiting' => array_map(fn (Proposal $proposal) => $this->entries->proposal($proposal, $timezone), $changes->waitingProposals),
        ];
    }

    private static function day(LocalDate $date, string $timezone): CarbonImmutable
    {
        return CarbonImmutable::parse((string) $date, $timezone);
    }
}
