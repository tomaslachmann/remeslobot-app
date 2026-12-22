<?php

namespace Tests\Support\Conversation;

use App\Domain\Events\Schema\Field;
use App\Domain\Events\TellsConversation;
use Closure;

/**
 * Přihlášený typ události (#2196): den, který řemeslník v aplikaci nechal volný; `silent` = rozhovoru nic neříká.
 */
class ToldTestEvent implements TellsConversation
{
    protected const string ACTION = 'day_left_free';

    /** @var array<string, Closure> jak typ proti kontraktu selže, podle jména typu */
    public static array $failing = [];

    /** @var list<int> kolik událostí dostalo každé volání */
    public static array $calls = [];

    public function name(): string
    {
        return 'test.told';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'test';
    }

    public function payload(): array
    {
        return ['day' => Field::date(), 'silent' => Field::boolean()];
    }

    public function toldFacts(array $events): array
    {
        self::$calls[] = count($events);
        if (isset(self::$failing[$this->name()])) {
            (self::$failing[$this->name()])();
        }
        $told = [];
        foreach ($events as $event) {
            if ($event->payload['silent'] === false) {
                $told[$event->id] = ['action' => static::ACTION, 'day' => $event->payload['day']];
            }
        }

        return $told;
    }
}
