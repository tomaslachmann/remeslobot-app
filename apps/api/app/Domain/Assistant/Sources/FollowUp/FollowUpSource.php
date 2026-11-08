<?php

namespace App\Domain\Assistant\Sources\FollowUp;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Sources\TurnSource;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Assistant\Tools\ReplyCustomer\Check\ClaimCheck;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use Carbon\CarbonImmutable;

/**
 * Navazující tah (CONTEXT: Navazující tah; #731): vstupem jsou jen slova řemeslníka z návrhu, na který tah
 * navazuje, ne odpovědi z jiných karet. Vyřízené zprávy má Bára v historii až do konce místnosti, aby
 * věděla, co už zákazník dostal; druhou šablonu předání zákazník nedostane, tu už má.
 */
final readonly class FollowUpSource implements TurnSource
{
    public function __construct(private TurnJournal $journal) {}

    public function name(): string
    {
        return TurnJournal::FOLLOW_UP;
    }

    public function inputs(AssistantTurn $turn, TurnSubject $subject, array $channels): TurnInputs
    {
        $proposal = $this->proposal($turn);
        $said = self::said($proposal);
        $channel = RoomMessage::query()->whereKey($turn->lastInputId)->value('channel');

        return $said !== null && is_string($channel)
            ? new TurnInputs([new TurnInput($turn->lastInputId, $channel, $said, $proposal?->answered_at ?? CarbonImmutable::now(), from: TurnInput::FROM_TRADESMAN)], RoomCustomer::of($turn->subjectId), historyToEnd: true)
            : new TurnInputs([], null);
    }

    public function checkFacts(AssistantTurn $turn): array
    {
        $said = self::said($this->proposal($turn));

        return $said === null ? [] : [['kind' => ClaimCheck::TRADESMAN_WORDS, 'content' => ['said' => $said]]];
    }

    public function templateOnFallback(): bool
    {
        return false;
    }

    private function proposal(AssistantTurn $turn): ?Proposal
    {
        $id = $this->journal->followUpOf($turn);

        return $id === null ? null : Proposal::query()->find($id);
    }

    private static function said(?Proposal $proposal): ?string
    {
        $said = $proposal?->answer['text'] ?? null;

        return is_string($said) ? $said : null;
    }
}
