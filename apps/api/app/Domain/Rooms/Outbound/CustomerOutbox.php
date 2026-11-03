<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use LogicException;

/**
 * Hranice odchozích zpráv parťáka zákazníkovi: jediné místo, kudy zprávu do místnosti předává
 * tah (šablona) i exekutor návrhů (schválená odpověď). Určí kanál (jediné pravidlo výběru,
 * {@see self::send()}), vstup, na který zpráva odpovídá, a personu, a předá ji portu
 * {@see OutboundMessages}.
 *
 * Oznámení AI tu nerozhoduje: přidá ho odchozí zpráva až při převzetí k odeslání, podle zpráv,
 * které zákazníkovi v kanálu opravdu odešly (ADR 0033). Zpráva z hranice proto nezávisí na
 * stavu dřívějších zpráv a opakované předání po pádu složí stejnou zprávu (stejný klíč, stejný
 * obsah), i když řemeslník mezitím něco vrátil.
 *
 * Když není kam odpovědět (vstup zmizel, místnost nemá příchozí zprávu), vrátí odmítnutí
 * {@see RefuseOutbound} s kódem, ne výjimku: exekutor návrhů je jeden konzument pro všechny
 * firmy a výjimka by ho zastavila.
 */
final readonly class CustomerOutbox
{
    public function __construct(
        private Container $container,
        private RoomTimeline $timeline,
        private AssistantPersonas $personas,
        private Channels $channels,
        private Actions $actions,
    ) {}

    /** Je `$inputId` příchozí zpráva místnosti `$roomId` (vstup, na který jde odpovědět)? */
    public function canReplyTo(string $roomId, string $inputId): bool
    {
        return $this->timeline->replyChannel($roomId, $inputId) !== null;
    }

    /**
     * Jde odchozí zprávu `$messageId` místnosti `$roomId` po souhlasu řemeslníka poslat znovu
     * ({@see RequeueMessage::resendable()}; `$reason` = důvod, proč ji dispečer stáhl)?
     */
    public function resendable(string $roomId, string $messageId, ?string $reason): bool
    {
        $message = Str::isUuid($messageId)
            ? RoomMessage::query()->whereKey($messageId)->where('room_id', $roomId)->where('direction', MessageDirection::Outbound)->first()
            : null;

        return $message !== null && RequeueMessage::resendable($message, $reason);
    }

    /**
     * Jediné pravidlo výběru kanálu: kanál vstupu, na který zpráva odpovídá (`$replyTo`; `null` =
     * poslední příchozí zprávy místnosti), převedený modulem kanálu na kanál psané odpovědi (na
     * hovor SMS, ADR 0036). Zmizelý vstup se nenahrazuje jinou zprávou. Šablonu tahu na hovor
     * neposílá: řekne ji Bára v hovoru (`spoken_in_call`, šev pro #45).
     *
     * @param  string|null  $replyTo  vstup místnosti, na který zpráva odpovídá
     */
    public function send(Actor $actor, string $roomId, MessageTemplate|ApprovedReply $content, InitiatedBy $initiatedBy, string $idempotencyKey, ?string $replyTo = null): Result
    {
        $companyId = $actor->companyId ?? throw new LogicException('Zprávu zákazníkovi posílá parťák za firmu.');
        $message = CompanyContext::run($companyId, function () use ($companyId, $roomId, $content, $initiatedBy, $replyTo) {
            $inbound = $this->timeline->replyInput($roomId, $replyTo);
            if ($inbound === null) {
                return RefuseOutbound::nowhere($roomId, $replyTo);
            }
            $source = $this->channels->get($inbound->channel);
            if ($source->spokenReplies() && $content->partOfConversation()) {
                return RefuseOutbound::spoken($roomId, $replyTo);
            }
            $channel = $source->replyVia();

            return new OutboundMessage($companyId, $roomId, $channel, $inbound->id, $content, $initiatedBy, $this->personas->of($companyId));
        });

        // Odmítnutí má vlastní klíč: klíč zprávy patří portu (#36) a jeho záznamu příkazu.
        return $message instanceof RefuseOutbound
            ? $this->actions->run($actor, $message, "{$idempotencyKey}:refused")
            : $this->container->make(OutboundMessages::class)->send($actor, $message, $idempotencyKey);
    }
}
