<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Container\Container;
use LogicException;

/**
 * Hranice odchozích zpráv parťáka zákazníkovi: jediné místo, kudy zprávu do místnosti předává
 * tah (šablona) i exekutor návrhů (schválená odpověď). Určí kanál (jediné pravidlo výběru,
 * {@see self::channel()}), personu a jestli zpráva nese oznámení AI, a předá ji portu
 * {@see OutboundMessages}.
 *
 * Oznámení AI nese první zpráva parťáka v kanálu místnosti. Posuzuje se podle pořadí zpráv
 * místnosti, ne podle hodin: u odpovědi na vstup (`$replyTo`) jen zprávy parťáka před ním, takže
 * opakované předání téže odpovědi po pádu složí stejnou zprávu (stejný klíč, stejný obsah).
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

    /** Jsou odchozí zprávy (#36) napojené? Bez nich zákazník nic nedostane. */
    public function available(): bool
    {
        return $this->container->bound(OutboundMessages::class);
    }

    /** Je `$inputId` příchozí zpráva místnosti `$roomId` (vstup, na který jde odpovědět)? */
    public function canReplyTo(string $roomId, string $inputId): bool
    {
        return $this->timeline->replyChannel($roomId, $inputId) !== null;
    }

    /**
     * Jediné pravidlo výběru kanálu: kanál vstupu, na který zpráva odpovídá (`$replyTo`; `null` =
     * poslední příchozí zprávy místnosti), převedený modulem kanálu na kanál psané odpovědi (na
     * hovor SMS, ADR 0036). Zmizelý vstup se nenahrazuje jinou zprávou.
     *
     * @param  string|null  $replyTo  vstup místnosti, na který zpráva odpovídá
     */
    public function send(Actor $actor, string $roomId, MessageTemplate|ApprovedReply $content, InitiatedBy $initiatedBy, string $idempotencyKey, ?string $replyTo = null): Result
    {
        $companyId = $actor->companyId ?? throw new LogicException('Zprávu zákazníkovi posílá parťák za firmu.');
        $message = CompanyContext::run($companyId, function () use ($companyId, $roomId, $content, $initiatedBy, $replyTo) {
            $inbound = $this->timeline->replyChannel($roomId, $replyTo);
            if ($inbound === null) {
                return RefuseOutbound::nowhere($roomId, $replyTo);
            }
            $channel = $this->channels->get($inbound)->replyVia();
            $persona = $this->personas->of($companyId);
            $disclosure = $this->timeline->assistantWrote($roomId, $channel, $replyTo) ? null : AiDisclosure::text($persona);

            return new OutboundMessage($roomId, $channel, $content, $initiatedBy, $persona, $disclosure);
        });

        // Odmítnutí má vlastní klíč: klíč zprávy patří portu (#36) a jeho záznamu příkazu.
        return $message instanceof RefuseOutbound
            ? $this->actions->run($actor, $message, "{$idempotencyKey}:refused")
            : $this->container->make(OutboundMessages::class)->send($actor, $message, $idempotencyKey);
    }
}
