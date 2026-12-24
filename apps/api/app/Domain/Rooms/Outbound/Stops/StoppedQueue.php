<?php

namespace App\Domain\Rooms\Outbound\Stops;

use App\Domain\Company\Company;
use App\Domain\Rooms\CustomerMessages\CustomerMessages;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Time\SpokenTime;

/**
 * Které zprávy čekající ve frontě teď neodejdou, protože je zastaví zákaz zákazníka (#2064, živá zkouška 34): fakt do
 * výsledku úkonu, kterým řemeslník zákaz zadá, ať Bára hned ví, že schválená ranní zpráva neodejde, a neřekne „odejde“.
 * Rozhoduje stejná kontrola jako převzetí ({@see CustomerStop::forbidding()}, {@see CustomerStop::silencing()},
 * {@see CustomerStop::unshown()}); zpráva se tím nestahuje, stáhne ji až převzetí. Ve firmě z kontextu (RLS).
 */
final readonly class StoppedQueue
{
    /** Délka úryvku zprávy ve větě. */
    private const int EXCERPT = 60;

    private const string NOTE = 'Zprávy, které čekaly na odeslání, teď neodejdou: %s';

    public function __construct(private MessageOrigins $origins) {}

    /** Věta pro výsledek úkonu, nebo `null`, když žádná čekající zpráva tím neodejde. */
    public function note(): ?string
    {
        $timezone = Company::current()->timezone;
        $lines = [];
        $queued = RoomMessage::query()->where('direction', MessageDirection::Outbound)->where('status', OutboundStatus::Queued)->orderBy('created_at')->orderBy('id')->get();
        foreach ($queued as $message) {
            $origin = $message->initiated_by === null ? null : $this->origins->of($message->initiated_by);
            $stop = $origin === null ? null
                : CustomerStop::forbidding($message, $origin) ?? CustomerStop::silencing($message) ?? CustomerStop::unshown($message, $origin);
            if ($stop === null) {
                continue;
            }
            $due = $message->dueAt();
            $lines[] = sprintf(
                '%s, „%s“%s. %s',
                RoomCustomer::person($message->room_id)?->shownName() ?? 'zákazník',
                CustomerMessages::shortened($message->body, self::EXCERPT),
                $due === null ? '' : ', měla odejít '.SpokenTime::of($due, $timezone),
                StopFacts::why($stop->reason),
            );
        }

        return $lines === [] ? null : sprintf(self::NOTE, implode(' ', $lines));
    }
}
