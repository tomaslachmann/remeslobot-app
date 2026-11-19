<?php

namespace App\Domain\Assistant\Gate\SilentCustomer;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Assistant\FollowUp\LeftWaiting\CustomerLeftWaiting;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Questions\ClosingNote;
use App\Domain\Rooms\Outbound\Questions\Notes\Cards\CardsClosedNote;
use App\Domain\Rooms\Outbound\Questions\WithdrawalQuestion;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * Dispečer stáhl zprávu Báry, protože řemeslník mezitím zapnul „mluvím jen já“ ({@see ClaimMessage::SILENT_MODE},
 * #1175). Rozhodnutí orchestrátora: stažení se chová jako krok brány {@see SilentCustomerStep} (#1071). Text
 * zprávy jde řemeslníkovi jako karta s příkazem `customer_reply` (stejná věta a příkaz jako karta z tahu,
 * {@see ReplyCustomerTool}) a zákazník dostane šablonu předání, ne ticho. Kartu schválenou po vypnutí režimu
 * příkaz pošle (rozhodnutí 2 v #182).
 *
 * Modul leží u kroku brány, protože dělá totéž v dispečeru; modul Assistant ho registruje do registru otázek
 * odchozích zpráv (`RoomsServiceProvider::QUESTIONS`).
 *
 * Karta patří tahu, ze kterého zpráva je (`turn_id` z klíče zprávy), takže původ po schválení určí kód podle
 * tahu jako u karty z brány; zpráva bez tahu dostane nejpřísnější původ (`CustomerReplyCommand`). Šablona předání
 * jde pod klíčem zprávy, takže ji pozná i {@see CustomerLeftWaiting} a po zamítnuté kartě druhou zprávu nepošle.
 * Karta nese jen text, tvrzení zpráva neuchovává: při schválení se znovu neověřují, řemeslník schvaluje přesně
 * text, který vidí. Klíče jsou ze zprávy, opakované zpracování druhou kartu ani šablonu nepošle.
 */
final readonly class SilentModeQuestion implements WithdrawalQuestion
{
    public function __construct(
        private Proposals $proposals,
        private CustomerOutbox $outbox,
        private MessageTemplates $templates,
        private AssistantPersonas $personas,
    ) {}

    public function name(): string
    {
        return ClaimMessage::SILENT_MODE;
    }

    public function keyPrefix(string $messageId): string
    {
        return "outbound:silent:{$messageId}:";
    }

    public function closingNote(RoomMessage $message): ClosingNote
    {
        return new CardsClosedNote;
    }

    public function ask(RoomMessage $message, int $attempt, ?string $reason, ?string $localDate): Result
    {
        $actor = Actor::assistant($message->company_id);
        $replyTo = $message->reply_to_id ?? throw new LogicException("Odchozí zpráva {$message->id} na nic neodpovídá.");
        $initiatedBy = $message->initiated_by ?? throw new LogicException("Zpráva {$message->id} nemá původ.");
        $key = $message->idempotency_key ?? $this->keyPrefix($message->id);

        $card = $this->proposals->raise($actor, new RaiseProposal(
            ApprovalType::NAME,
            RoomSubject::NAME,
            $message->room_id,
            [
                'text' => $this->personas->of($message->company_id)->gender->pick(...ReplyCustomerTool::CARD),
                'command' => ['type' => CustomerReplyCommand::NAME, 'input' => CustomerReplyCommand::call($initiatedBy, ['text' => $message->body], $replyTo)->input],
            ],
            $this->keyPrefix($message->id).$attempt,
            turnId: TurnKey::turnId($key),
        ));
        if (! $card->ok()) {
            Log::warning('Kartu ke stažené zprávě v režimu „mluvím jen já“ se nepodařilo založit.', ['message_id' => $message->id, 'code' => $card->data['code'] ?? null, 'reason' => $card->reason]);
        }
        $this->handOff($actor, $message, $replyTo, "{$key}:silent_handoff");

        return $card;
    }

    /** Šablona předání jako odpověď na vstup, na který zpráva odpovídala; pod klíčem se znovu neposílá (text skládá persona, #1061). */
    private function handOff(Actor $actor, RoomMessage $message, string $replyTo, string $key): void
    {
        if ($this->outbox->hasMessage([$key])) {
            return;
        }
        $rendered = $this->templates->render(HandoffTemplate::NAME);
        $origin = $rendered->turnOrigin() ?? throw new LogicException('Šablona předání nemá původ odpovědi.');
        $sent = $this->outbox->send($actor, $message->room_id, $rendered, $origin, $key, $replyTo);

        if (! $sent->ok()) {
            Log::warning('Odchozí zprávy odmítly šablonu předání ke stažené zprávě v režimu „mluvím jen já“.', ['message_id' => $message->id, 'code' => $sent->data['code'] ?? null, 'reason' => $sent->reason]);
        }
    }
}
