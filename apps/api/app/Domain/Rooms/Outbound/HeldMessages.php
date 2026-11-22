<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Settings\OutboundSettingsLock;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;

/**
 * Zprávy zdržené tichými hodinami, kterým se okno rozšířilo (řemeslník dovolil připomínky
 * o víkendu): zdržení zruší, ať převzetí ({@see ClaimMessage}) okno spočítá znovu a zpráva
 * odejde ještě ve své platnosti. Volá se pod výhradním zámkem nastavení ({@see OutboundSettingsLock}),
 * takže zprávy zdržené podle starého nastavení už jsou zapsané a výběr je vidí. Zámek místnosti
 * před zámkem zprávy, jako zařazení a převzetí.
 */
final class HeldMessages
{
    /**
     * @return list<string> ID zpráv, kterým se zdržení zrušilo
     */
    public static function release(ActionContext $context, string $window): array
    {
        $held = RoomMessage::query()->where('status', OutboundStatus::Queued)->where('send_window', $window)
            ->whereNotNull('held_until')->orderBy('id')->get(['id', 'room_id']);
        $rooms = array_values(Room::query()->whereIn('id', $held->pluck('room_id')->unique()->values())->get()->all());
        // Přiřazení místnosti i sloučení lidí berou před zámky místností sdílený zámek nastavení, takže pořadí sedí.
        RoomRecords::lockMany($context, $rooms);
        $released = [];

        foreach ($held as $heldMessage) {
            $message = LockedAggregate::find(RoomMessage::class, $heldMessage->id);

            if ($message->status === OutboundStatus::Queued && $message->held_until !== null) {
                AggregateVersion::advance($message, $message->version);
                $message->fill(['held_until' => null])->save();
                $released[] = $message->id;
            }
        }

        return $released;
    }
}
