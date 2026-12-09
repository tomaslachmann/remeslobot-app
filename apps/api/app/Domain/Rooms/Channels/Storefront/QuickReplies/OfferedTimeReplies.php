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
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Časy z nabídky Báry jako tlačítka ve výloze (#1815, ADR 0049 zásada 8). Tlačítka jsou rychlé odpovědi jen pro
 * zprávu, která je poslední odchozí v místnosti a po které zákazník ještě nic nepsal; po další zprávě Báry nebo
 * zákazníka zmizí. Časy jsou ze strukturovaných tvrzení zprávy ({@see OffersTimes}), text nikdo neparsuje (ADR 0041).
 *
 * Ťuknutí odešle zákazníkovu zprávu stejnou cestou jako napsanou (text tlačítka, {@see self::text()}), původ „ťuknuto“ se u zprávy
 * výlohy neukládá (nemá kam bez migrace). Čte v kontextu firmy zprávy.
 */
final readonly class OfferedTimeReplies
{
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
            $starts = $this->starts($message, $timezone);
            if ($starts !== []) {
                $offers[$message->id] = array_map(fn (CarbonImmutable $start): string => self::text($start, $timezone), $starts);
            }
        }

        return $offers;
    }

    /**
     * Text tlačítka i zprávy, která z něj odejde, např. „Ve středu 11. listopadu v 10:00“: jediné místo pevného textu
     * pro zákazníka (ke schválení zakladatelem).
     */
    public static function text(CarbonImmutable $start, Timezone $timezone): string
    {
        return Str::ucfirst(SpokenTime::on($start, $timezone));
    }

    /**
     * Různé začátky z tvrzení zprávy, které ještě nenastaly a jejichž text se vejde do {@see QuickReplies::MAX_LENGTH}
     * (delší se vynechá, neořezává), od nejbližšího, nejvýš {@see QuickReplies::MAX}.
     *
     * @return list<CarbonImmutable>
     */
    private function starts(RoomMessage $message, Timezone $timezone): array
    {
        $now = CarbonImmutable::now();
        $starts = [];
        foreach ($message->claims ?? [] as $claim) {
            $kind = is_string($claim['kind'] ?? null) ? $this->kinds->onSide($claim['kind'], tradesman: false) : null;
            if ($kind instanceof OffersTimes) {
                foreach ($kind->offeredStarts($claim) as $start) {
                    if ($start > $now && mb_strlen(self::text($start, $timezone)) <= QuickReplies::MAX_LENGTH) {
                        $starts[$start->getTimestamp()] = $start;
                    }
                }
            }
        }
        ksort($starts);

        return array_slice(array_values($starts), 0, QuickReplies::MAX);
    }
}
