<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\Settings\OutboundSettingsLock;
use App\Domain\Rooms\Outbound\Windows\Weekends\WeekendWindow;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;

/**
 * Zprávy s víkendovým oknem zdržené tichými hodinami, když se změnila dohoda o připomínkách o víkendu: zdržení zruší, ať převzetí
 * ({@see ClaimMessage}) okno spočítá znovu: zpráva odejde ještě ve své platnosti, nebo se zdrží a Bára se zeptá. Jen
 * zprávy, které tiché hodiny drží i při převzetí ({@see MessageOrigins::quiet()}); ta, které řemeslník sám zvolil
 * „Ráno v …“, by bez zdržení odešla hned v noci, a čeká proto na své ráno. Volá se pod výhradním zámkem nastavení
 * ({@see OutboundSettingsLock}), takže zprávy zdržené podle starého nastavení už jsou zapsané a výběr je vidí. Zámek
 * místnosti před zámkem zprávy, jako zařazení a převzetí.
 */
final class HeldMessages
{
    public static function releaseWeekends(ActionContext $context): void
    {
        $held = RoomMessage::query()->where('status', OutboundStatus::Queued)->where('send_window', WeekendWindow::NAME)
            ->whereIn('initiated_by', app(MessageOrigins::class)->quiet())->whereNotNull('held_until')->orderBy('id')->get(['id', 'room_id']);
        $rooms = array_values(Room::query()->whereIn('id', $held->pluck('room_id')->unique()->values())->get()->all());
        // Přiřazení místnosti i sloučení lidí berou před zámky místností sdílený zámek nastavení, takže pořadí sedí.
        RoomRecords::lockMany($context, $rooms);

        foreach ($held as $heldMessage) {
            $message = LockedAggregate::find(RoomMessage::class, $heldMessage->id);

            if ($message->status === OutboundStatus::Queued && $message->held_until !== null) {
                AggregateVersion::advance($message, $message->version);
                $message->fill(['held_until' => null])->save();
            }
        }
    }
}
