<?php

namespace App\Domain\Assistant\Modes\Tradesman\Changes;

use App\Domain\Assistant\Modes\Tradesman\Changes\Answered\AnsweredMessages;
use App\Domain\Assistant\Subjects\Conversation\EntryDigest;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Company\Company;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Conversation\Changes\ChangesSince;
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
     * @return array<string, mixed>
     */
    public function of(ChangesSince $changes, LocalDate $today): array
    {
        $timezone = Company::current()->timezone->name;
        $seenAt = $changes->seenAt?->setTimezone($timezone);

        $name = TradesmanProfile::accountName(UserContext::active());
        $gender = TradesmanProfile::accountGender(UserContext::active());
        $messages = $this->answered->of($changes->entries);

        return [
            // Jméno účtu, kterému věta patří (#571): v datech, ne v prefixu sdíleném ve firmě.
            ...($name === null ? [] : ['tradesman_name' => $name]),
            // Rod účtu (#483): bez rodu klíč chybí a věta zůstane neutrální, nic se z jména nedomýšlí (ADR 0041).
            ...($gender === null ? [] : ['tradesman_gender' => $gender->value]),
            'today' => (string) $today,
            'today_weekday' => TurnClock::weekday(self::day($today, $timezone)),
            'seen_at' => $seenAt?->format(DATE_ATOM),
            'seen_weekday' => $seenAt === null ? null : TurnClock::weekday($seenAt),
            'seen_days_ago' => $changes->seenOn === null ? null : (int) self::day($changes->seenOn, $timezone)->diffInDays(self::day($today, $timezone)),
            'changes_total' => $changes->things,
            'changes' => $this->entries->fulls($changes->entries, $timezone),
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
