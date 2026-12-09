<?php

namespace App\Domain\Rooms\Channels\Storefront\QuickReplies;

use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\OffersTimes;
use App\Domain\Company\Company;
use App\Domain\Conversation\Kinds\TextAssistant\QuickReplies;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;

/**
 * Časy z nabídky Báry jako tlačítka ve výloze (#1815, ADR 0049 zásada 8). Tlačítka jsou rychlé odpovědi jen pro
 * zprávu, která je poslední odchozí v místnosti a po které zákazník ještě nic nepsal; po další zprávě Báry nebo
 * zákazníka zmizí. Časy jsou ze strukturovaných tvrzení zprávy ({@see OffersTimes}), text nikdo neparsuje (ADR 0041).
 *
 * Ťuknutí odešle zákazníkovu zprávu stejnou cestou jako napsanou ({@see self::TAKE}), původ „ťuknuto“ se u zprávy
 * výlohy neukládá (nemá kam bez migrace). Čte v kontextu firmy zprávy.
 */
final readonly class OfferedTimeReplies
{
    /** Text tlačítka i zprávy, která z něj odejde: jediné místo pevného textu pro zákazníka (ke schválení zakladatelem). */
    public const string TAKE = 'Beru %s';

    public function __construct(private ClaimKinds $kinds) {}

    /**
     * Rychlé odpovědi zpráv `$messages` místnosti `$roomId` podle id zprávy; zpráva bez nabídky nebo už nejnovější
     * chybí. Bez zprávy s tvrzeními se do databáze nesahá.
     *
     * @param  iterable<RoomMessage>  $messages
     * @return array<string, list<string>>
     */
    public function for(string $roomId, iterable $messages): array
    {
        $candidates = [];
        foreach ($messages as $message) {
            if (($message->claims ?? []) !== [] && $message->direction === MessageDirection::Outbound) {
                $candidates[] = $message;
            }
        }
        if ($candidates === []) {
            return [];
        }
        $latest = RoomMessage::query()->where('room_id', $roomId)->where('channel', 'storefront')
            ->where('direction', MessageDirection::Outbound->value)->whereIn('status', OutboundStatus::reached())
            ->orderByDesc('created_at')->orderByDesc('id')->value('id');
        $answered = RoomMessage::query()->where('room_id', $roomId)->where('channel', 'storefront')
            ->where('direction', MessageDirection::Inbound->value)->max('created_at');
        $timezone = Company::current()->timezone;

        $offers = [];
        foreach ($candidates as $message) {
            if ($message->id !== $latest || (is_string($answered) && CarbonImmutable::parse($answered) > $message->created_at)) {
                continue;
            }
            $starts = $this->starts($message);
            if ($starts !== []) {
                $offers[$message->id] = array_map(fn (CarbonImmutable $start): string => sprintf(self::TAKE, SpokenTime::of($start, $timezone)), $starts);
            }
        }

        return $offers;
    }

    /**
     * Různé začátky z tvrzení zprávy, od nejbližšího, nejvýš {@see QuickReplies::MAX}.
     *
     * @return list<CarbonImmutable>
     */
    private function starts(RoomMessage $message): array
    {
        $starts = [];
        foreach ($message->claims ?? [] as $claim) {
            $kind = is_string($claim['kind'] ?? null) ? $this->kinds->onSide($claim['kind'], tradesman: false) : null;
            if ($kind instanceof OffersTimes) {
                foreach ($kind->offeredStarts($claim) as $start) {
                    $starts[$start->getTimestamp()] = $start;
                }
            }
        }
        ksort($starts);

        return array_slice(array_values($starts), 0, QuickReplies::MAX);
    }
}
