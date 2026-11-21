<?php

namespace App\Domain\Assistant\Tools\ResendJudgment;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\Dossier\OpenItems\Resends\ResendItems;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubjects;
use App\Domain\Assistant\Tools\ResendJudgment\Resend\ResendMessageTool;
use App\Domain\Assistant\Tools\ResendJudgment\Withdraw\WithdrawMessageTool;
use App\Domain\Rooms\Outbound\Resend\ResendJudgments;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Společné jádro nástrojů úsudku nad „Poslat znovu?“ (#199): {@see ResendMessageTool} a {@see WithdrawMessageTool}.
 * Zprávu, o které model rozhoduje, najde jen v místnosti subjektu tahu a jen tehdy, když nad ní úsudek čeká
 * ({@see ResendJudgments}, ve složce část {@see ResendItems::NAME}). Zpráva jiné místnosti nebo firmy je pro model
 * ID, které neexistuje. Zákazník volání je zákazník té místnosti, nikdy z argumentu modelu.
 *
 * Služby bere z kontejneru až při použití: nástroje drží katalog celý běh workeru (`TurnToolsGraphTest`) a složka
 * přes registr subjektů závisí na registru režimů.
 */
final readonly class JudgedMessages
{
    /** Výsledek pro model, když zpráva na úsudek nečeká. */
    public const string NOT_PENDING = 'Tahle zpráva na tvoje rozhodnutí nečeká (ve složce není v '.ResendItems::NAME.'), nic se nestalo.';

    /**
     * Zpráva `$messageId` místnosti tahu, nad kterou úsudek čeká, a schválená karta „Poslat znovu?“; jinak `null`.
     *
     * @return array{message_id: string, proposal_id: string}|null
     */
    public function find(AssistantTurn $turn, mixed $messageId): ?array
    {
        $roomId = $this->roomOf($turn);
        if ($roomId === null || ! is_string($messageId) || ! Str::isUuid($messageId)) {
            return null;
        }

        return CompanyContext::run($turn->companyId, function () use ($roomId, $messageId): ?array {
            $message = RoomMessage::query()->whereKey($messageId)->where('room_id', $roomId)->first();
            $proposalId = $message === null ? null : app(ResendJudgments::class)->pendingProposal($message);

            return $message === null || $proposalId === null ? null : ['message_id' => $message->id, 'proposal_id' => $proposalId];
        });
    }

    /** Zákazník místnosti tahu. */
    public function person(AssistantTurn $turn): ?string
    {
        $roomId = $this->roomOf($turn);

        return $roomId === null ? null : CompanyContext::run($turn->companyId, fn (): ?string => RoomCustomer::of($roomId));
    }

    private function roomOf(AssistantTurn $turn): ?string
    {
        return CompanyContext::run($turn->companyId, function () use ($turn): ?string {
            try {
                return app(DossierSubjects::class)->get($turn->subjectType)->focus($turn->subjectId)['room_id'];
            } catch (ModelNotFoundException) {
                return null;
            }
        });
    }
}
