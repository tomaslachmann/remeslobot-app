<?php

namespace App\Domain\Rooms\Outbound\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Company\Company;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Domain\Rooms\Outbound\Rechecks\Rechecks;
use App\Domain\Rooms\Outbound\StatusChange;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomTimeline;
use LogicException;

/**
 * Dispečer bere zralou zprávu z fronty k odeslání (`queued → dispatching`). Těsně předtím,
 * pod zámkem místnosti a zprávy, znovu zkontroluje pevné hranice:
 * - tiché hodiny podle nastavení platného teď (zpráva počká dál, `held`);
 * - u zahajované zprávy přeověření ({@see Rechecks}): když už neplatí, neodešle se
 *   (`withdrawn`, rozhodnutí zakladatele 3. 11. 2026, bod 6);
 * - oznámení AI (ADR 0033): když zákazníkovi v kanálu ještě žádná zpráva parťáka neodešla,
 *   zpráva jím začne. Rozhoduje se až tady, ne při zařazení, takže ho neztratí vrácená ani
 *   stažená dřívější zpráva; zámek místnosti řadí převzetí zpráv jedné místnosti za sebou.
 *
 * Zprávu, kterou mezitím někdo vrátil nebo vzal, nechá být. Výsledek `outcome`:
 * `dispatching`, `held`, `withdrawn`, nebo `skipped`.
 */
final readonly class ClaimMessage implements Action
{
    public function __construct(public string $messageId) {}

    public function handle(ActionContext $context): array
    {
        // Zámek místnosti před zámkem zprávy, ve stejném pořadí jako zařazení (místnost, pak řádek).
        $roomId = AggregateLookup::find(RoomMessage::class, $this->messageId)->room_id;
        RoomRecords::lock($context, AggregateLookup::find(Room::class, $roomId));
        $message = LockedAggregate::find(RoomMessage::class, $this->messageId);
        $now = now()->toImmutable();

        if ($message->status !== OutboundStatus::Queued || $message->dispatch_after > $now || ($message->held_until !== null && $message->held_until > $now)) {
            return ['outcome' => 'skipped', 'status' => $message->status?->value];
        }
        $origin = app(MessageOrigins::class)->of($message->initiated_by ?? throw new LogicException("Zpráva {$message->id} nemá původ."));

        if ($origin->heldByQuietHours()) {
            $opensAt = app(QuietHours::class)->opensAt(Company::current(), $now);

            if ($opensAt === null) {
                return $this->withdraw($context, $message, 'initiation_closed');
            }
            if ($opensAt > $now) {
                AggregateVersion::advance($message, $message->version);
                $message->fill(['held_until' => $opensAt])->save();

                return ['outcome' => 'held', 'held_until' => $opensAt->toIso8601ZuluString('microsecond')];
            }
        }
        if ($origin->rechecked()) {
            foreach (app(Rechecks::class)->all() as $recheck) {
                if (! $recheck->stillValid($message)) {
                    return $this->withdraw($context, $message, $recheck->name());
                }
            }
        }
        // Opakovaný pokus (`resend_message`) už oznámení nese, podruhé se nepřidá.
        $disclose = ! $message->ai_disclosure && ! app(RoomTimeline::class)->assistantReached($message->room_id, $message->channel);
        StatusChange::apply($context, $message, OutboundStatus::Dispatching, $disclose ? [
            'body' => AiDisclosure::text(app(AssistantPersonas::class)->of($message->company_id))." {$message->body}",
            'ai_disclosure' => true,
        ] : []);

        return ['outcome' => 'dispatching', 'attempt' => $message->attempt];
    }

    /**
     * @return array<string, mixed>
     */
    private function withdraw(ActionContext $context, RoomMessage $message, string $reason): array
    {
        StatusChange::apply($context, $message, OutboundStatus::Withdrawn, ['status_reason' => $reason]);

        return ['outcome' => 'withdrawn', 'reason' => $reason];
    }
}
