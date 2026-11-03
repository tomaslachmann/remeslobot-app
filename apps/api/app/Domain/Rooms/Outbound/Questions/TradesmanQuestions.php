<?php

namespace App\Domain\Rooms\Outbound\Questions;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\People\Person;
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
 * zahajovaných zpráv otázka (rozhodnutí zakladatele 3. 11. 2026, bod 3) a u zprávy, o které
 * se ani po dohledání neví, jestli došla, schválení „Poslat znovu?“ (bod 5). Klíč je odvozený
 * z podnětu, takže opakování druhý návrh nezaloží.
 */
final readonly class TradesmanQuestions
{
    public function __construct(private Proposals $proposals) {}

    /**
     * Strop zahajovaných zpráv odmítl zprávu do místnosti. Moje rozhodnutí (implementace): jedna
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
     * Ani dohledání neukázalo, jestli pokus zprávy došel; znovu jen po souhlasu. Moje rozhodnutí
     * (implementace): jméno zákazníka v 1. pádě („pro zákazníka Jan Novák“), ne skloňované
     * („Novákovi“), protože kód češtinu neskloňuje (ADR 0041).
     */
    public function deliveryUnknown(RoomMessage $message): Result
    {
        $name = CompanyContext::run($message->company_id, fn () => Person::query()
            ->whereKey(Room::query()->whereKey($message->room_id)->value('person_id'))
            ->value('display_name'));
        $text = is_string($name) && $name !== ''
            ? "Nevím, jestli zpráva pro zákazníka {$name} došla. Poslat znovu?"
            : 'Nevím, jestli zpráva zákazníkovi došla. Poslat znovu?';

        return $this->proposals->raise(Actor::assistant($message->company_id), new RaiseProposal(
            ApprovalType::NAME,
            RoomSubject::NAME,
            $message->room_id,
            ['text' => $text, 'command' => ['type' => ResendMessageCommand::NAME, 'input' => ['message_id' => $message->id]]],
            "outbound:{$message->id}:{$message->attempt}:unknown",
        ));
    }
}
