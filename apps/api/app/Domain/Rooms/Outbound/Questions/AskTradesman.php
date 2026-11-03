<?php

namespace App\Domain\Rooms\Outbound\Questions;

use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\Outbound\Events\AsksTradesman;
use App\Domain\Rooms\RoomMessage;

/**
 * Otázky řemeslníkovi po stažení nebo zdržení odchozí zprávy (strop, „Poslat i tak?“, zakázaný
 * víkend). Zakládá je konzument logu z události ({@see AsksTradesman}), která je v transakci se
 * stažením nebo zdržením: pád workeru po stažení otázku
 * neztratí (review #186, kolo 2). Jakou otázku, říká událost (`ask`, jméno modulu
 * {@see WithdrawalQuestion}); podle druhu se tu nevětví. Zprávu smazanou výmazem člověka přeskočí.
 */
final readonly class AskTradesman implements Consumer
{
    public function __construct(private WithdrawalQuestions $questions) {}

    public function name(): string
    {
        return 'rooms.outbound_questions';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Beginning;
    }

    public function handle(StoredEvent $event): void
    {
        $ask = $event->is(AsksTradesman::class) ? $event->payload['ask'] ?? null : null;
        $question = is_string($ask) ? $this->questions->find($ask) : null;
        $message = $question === null ? null : RoomMessage::query()->find($event->aggregateId);

        if ($question !== null && $message !== null) {
            $reason = $event->payload['reason'] ?? null;
            $attempt = $event->payload['attempt'] ?? null;
            $day = $event->payload['local_date'] ?? null;
            $question->ask($message, is_int($attempt) ? $attempt : $message->attempt, is_string($reason) ? $reason : null, is_string($day) ? $day : null);
        }
    }
}
