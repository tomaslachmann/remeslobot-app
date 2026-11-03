<?php

namespace App\Domain\Rooms\Outbound\Questions\Limit;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Question\Contents\InitiatedLimit\InitiatedLimitContent;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Domain\Rooms\Outbound\Limits\InitiatedLimit;
use App\Domain\Rooms\Outbound\Questions\WithdrawalQuestion;
use App\Domain\Rooms\RoomMessage;
use LogicException;

/**
 * Strop zahajovaných zpráv stáhl zprávu do místnosti: otázka řemeslníkovi (rozhodnutí
 * zakladatele 3. 11. 2026, bod 3). Moje rozhodnutí (implementace): jedna otázka na zákazníka
 * a den firmy, ne na každou staženou zprávu. Den je ten, za který převzetí počítalo strop; nese
 * ho událost stažení (review #186, kolo 3, O2).
 */
final readonly class LimitQuestion implements WithdrawalQuestion
{
    public const string NAME = InitiatedLimit::REASON;

    public function __construct(private Proposals $proposals) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function ask(RoomMessage $message, int $attempt, ?string $reason, ?string $localDate): Result
    {
        $day = $localDate ?? throw new LogicException("Stažení zprávy {$message->id} stropem nenese den.");

        return $this->proposals->raise(Actor::assistant($message->company_id), new RaiseProposal(
            QuestionType::NAME,
            RoomSubject::NAME,
            $message->room_id,
            ['kind' => InitiatedLimitContent::NAME, 'local_date' => $day, 'limit' => InitiatedLimit::PER_DAY],
            "outbound:limit:{$message->room_id}:{$day}",
        ));
    }
}
