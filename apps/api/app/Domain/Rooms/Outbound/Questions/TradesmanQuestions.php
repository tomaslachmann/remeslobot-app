<?php

namespace App\Domain\Rooms\Outbound\Questions;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\ResendMessage\ResendMessageCommand;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\Question\Contents\InitiatedLimit\InitiatedLimitContent;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Domain\Rooms\Outbound\Limits\InitiatedLimit;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;

/**
 * Co se odchozí zprávy ptají řemeslníka (návrh v místnosti zprávy, #31): po stropu
 * zahajovaných zpráv otázka (rozhodnutí zakladatele 3. 11. 2026, bod 3), u zprávy, o které
 * se ani po dohledání neví, jestli došla, schválení „Poslat znovu?“ (bod 5) a u zprávy, kterou
 * dispečer stáhl s otázkou, „Poslat i tak?“. Klíč je odvozený
 * z podnětu, takže opakování druhý návrh nezaloží.
 */
final readonly class TradesmanQuestions
{
    public function __construct(private Proposals $proposals) {}

    /**
     * Strop zahajovaných zpráv stáhl zprávu do místnosti. Moje rozhodnutí (implementace): jedna
     * otázka na zákazníka a den firmy, ne na každou odmítnutou zprávu, ať řemeslníka nezahltí.
     */
    public function limitReached(string $companyId, string $roomId): Result
    {
        $today = CompanyContext::run($companyId, fn () => (string) Company::current()->timezone->localDate(now()));

        return $this->proposals->raise(Actor::assistant($companyId), new RaiseProposal(
            QuestionType::NAME,
            RoomSubject::NAME,
            $roomId,
            ['kind' => InitiatedLimitContent::NAME, 'local_date' => $today, 'limit' => InitiatedLimit::PER_DAY],
            "outbound:limit:{$roomId}:{$today}",
        ));
    }

    /**
     * Ani dohledání neukázalo, jestli pokus zprávy došel (`$reason = null`, „Poslat znovu?“), nebo
     * ji dispečer stáhl a rozhodnutí nechal řemeslníkovi (`$reason`: `expired`, důvod
     * přeověření; „Poslat i tak?“). Návrh nese jen odkazy (zprávu, člověka, důvod), větu složí
     * aplikace (rozhodnutí zakladatele 3. 11. 2026: „Odkazy, větu složí aplikace“).
     */
    public function resend(RoomMessage $message, ?string $reason = null): Result
    {
        $personId = CompanyContext::run($message->company_id, fn () => Room::query()->whereKey($message->room_id)->value('person_id'));
        $input = ['message_id' => $message->id, 'person_id' => is_string($personId) ? $personId : null, ...($reason === null ? [] : ['reason' => $reason])];

        return $this->proposals->raise(Actor::assistant($message->company_id), new RaiseProposal(
            ApprovalType::NAME,
            RoomSubject::NAME,
            $message->room_id,
            ['command' => ['type' => ResendMessageCommand::NAME, 'input' => $input]],
            "outbound:{$message->id}:{$message->attempt}:".($reason ?? 'unknown'),
        ));
    }
}
