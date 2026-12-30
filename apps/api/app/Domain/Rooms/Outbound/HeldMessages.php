<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Company\Company;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Settings\OutboundSettingsLock;
use App\Domain\Rooms\Outbound\Windows\MessageWindows;
use App\Domain\Rooms\Outbound\Windows\WindowQuestion;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomTimeline;

/**
 * Zprávy čekající na dobu zpráv, když se změnila dohoda, podle které se počítá (doba zpráv firmy, připomínky o víkendu):
 * každá dostane nový čas ({@see SendTime::opensAt()}), i dřívější, a když ji nová doba do platnosti nepustí, Bára se zeptá
 * jako při zdržení ({@see WindowQuestion}). Zprávě, která podle nové dohody nemá kdy odejít, čas zůstane a rozhodne o ní až
 * převzetí ({@see ClaimMessage}); do té doby si to řemeslník může rozmyslet. Čas se přepíše, nemaže: stáří zprávy
 * ({@see RoomMessage::ageSince()}) se počítá od něj, takže mail, který čekal déle než den, nepropadne. Zprávě, která už
 * odejít měla a smí i teď, čas zůstane, jinak by ji změna dohody omladila.
 *
 * Volá se pod výhradním zámkem nastavení ({@see OutboundSettingsLock}), takže zprávy zdržené podle starého nastavení už
 * jsou zapsané a výběr je vidí. Zámek místnosti před zámkem zprávy, jako zařazení a převzetí.
 */
final class HeldMessages
{
    public static function recalculate(ActionContext $context): void
    {
        $held = RoomMessage::query()->where('status', OutboundStatus::Queued)->whereNotNull('held_until')->orderBy('id')->get(['id', 'room_id']);
        $rooms = array_values(Room::query()->whereIn('id', $held->pluck('room_id')->unique()->values())->get()->all());
        // Přiřazení místnosti i sloučení lidí berou před zámky místností sdílený zámek nastavení, takže pořadí sedí.
        RoomRecords::lockMany($context, $rooms);
        $now = app(RoomTimeline::class)->clock();

        foreach ($held as $heldMessage) {
            $message = LockedAggregate::find(RoomMessage::class, $heldMessage->id);
            $opensAt = $message->status === OutboundStatus::Queued && $message->held_until !== null ? app(SendTime::class)->opensAt($message, $now) : null;
            if ($opensAt === null || ($opensAt <= $now && $message->held_until <= $now)) {
                continue;
            }
            AggregateVersion::advance($message, $message->version);
            $message->fill(['held_until' => QuietHours::holdUntil($opensAt, $message->valid_until)])->save();
            if ($opensAt > $now) {
                app(WindowQuestion::class)->askIfHeld($context, Company::current(), app(MessageWindows::class)->get((string) $message->send_window), $message, $now);
            }
        }
    }
}
