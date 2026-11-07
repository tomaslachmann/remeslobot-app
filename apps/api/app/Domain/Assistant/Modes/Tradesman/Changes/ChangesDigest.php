<?php

namespace App\Domain\Assistant\Modes\Tradesman\Changes;

use App\Domain\Assistant\Modes\Tradesman\Changes\Answered\AnsweredMessages;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Subjects\Conversation\EntryDigest;
use App\Domain\Company\Company;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Conversation\Changes\ChangesSince;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Proposals\Proposal;
use App\Support\Tenancy\UserContext;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

/**
 * Změny od Minule jako data pro model, který skládá větu o změnách (#461): odkdy (dnešek a čas,
 * kdy řemeslník rozhovor viděl, v pásmu firmy; „teď“ ne, věta platí celý den), poslední věci se vším, co z nich řemeslník vidí (text, blok se
 * sloty, návrh s obsahem), zprávy řemeslníka, na které odpovídají ({@see AnsweredMessages}; bez nich
 * klíč chybí), a čekající návrhy, k tomu celé počty. Čte ve firmě a v rozhovoru uživatele z kontextu
 * volajícího.
 */
final readonly class ChangesDigest
{
    public function __construct(private EntryDigest $entries, private AnsweredMessages $answered) {}

    /**
     * TODO(#483): v datech chybí rod řemeslníka, model ani soudce tak neví, jestli říct
     * „jsi byl“, nebo „jsi byla“. Případ srovnání `veta-srovnani-rod-zena-bez-napovedy` je do té doby vyřazený.
     *
     * @return array<string, mixed>
     */
    public function of(ChangesSince $changes, LocalDate $today): array
    {
        $timezone = Company::current()->timezone->name;
        $seenAt = $changes->seenAt?->setTimezone($timezone);
        $referenced = array_values(array_filter(array_map(fn (ConversationEntry $entry) => $entry->proposal_id, $changes->entries)));
        $proposals = [];
        foreach ($referenced === [] ? [] : Proposal::query()->whereKey($referenced)->get() as $proposal) {
            $proposals[$proposal->id] = $proposal;
        }

        $name = TradesmanProfile::accountName(UserContext::active());
        $messages = $this->answered->of($changes->entries);

        return [
            // Jméno účtu, kterému věta patří (#571): v datech, ne v prefixu sdíleném ve firmě.
            ...($name === null ? [] : ['tradesman_name' => $name]),
            'today' => (string) $today,
            'today_weekday' => ConversationTurnSubject::weekday(self::day($today, $timezone)),
            'seen_at' => $seenAt?->format(DATE_ATOM),
            'seen_weekday' => $seenAt === null ? null : ConversationTurnSubject::weekday($seenAt),
            'seen_days_ago' => $changes->seenOn === null ? null : (int) self::day($changes->seenOn, $timezone)->diffInDays(self::day($today, $timezone)),
            'changes_total' => $changes->things,
            'changes' => array_map(fn (ConversationEntry $entry) => $this->entries->full(
                $entry, $timezone, $proposals[$entry->proposal_id ?? ''] ?? null,
            ), $changes->entries),
            // Jeho zprávy nejsou změny (#590): mimo `changes` i počty, bez nich klíč chybí a data jsou jako dřív.
            ...($messages === [] ? [] : ['tradesman_messages' => $messages]),
            'waiting_total' => $changes->waiting,
            'waiting_by_type' => $changes->waitingByType,
            'waiting' => array_map(fn (Proposal $proposal) => $this->entries->proposal($proposal, $timezone), $changes->waitingProposals),
        ];
    }

    private static function day(LocalDate $date, string $timezone): CarbonImmutable
    {
        return CarbonImmutable::parse((string) $date, $timezone);
    }
}
