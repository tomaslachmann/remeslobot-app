<?php

namespace Tests\Support\Assistant;

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use Closure;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\People;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/**
 * Scéna pro testy, kterým karta zprávy zákazníkovi slouží jako vozidlo (#2064 D0): `write_customer` v tahu řemeslníka pod
 * dohodou o zprávách „zeptej se“ založí kartu z téhož znění ({@see WriteCustomerTool}, #2072). Zákazník je po představení
 * (dostal už jednu zahájenou zprávu), takže první volání nedostane větu o představení a karta vznikne napoprvé.
 */
final class WriteCustomerScene
{
    /** Odchozí zprávy jdou přes frontu s tichými hodinami ({@see Outbound}). */
    public static function bindOutbound(): void
    {
        Outbound::registerTestModules();
        app()->bind(OutboundMessages::class, OutboundQueue::class);
    }

    /** Fronta odchozích zpráv a k tomu tahy a jména se v testu nespouštějí. */
    public static function install(): void
    {
        self::bindOutbound();
        Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    }

    /** Dohoda o zprávách „zeptej se“ nad výchozí dohodou firmy. */
    public static function asks(Appointments $scene): void
    {
        $default = Rules::messagesDefault($scene->company);
        Outbound::at(now('Europe/Prague')->addMinute()->format('Y-m-d H:i'));
        Rules::id(Rules::agree($scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages'], supersedes: $default));
    }

    /**
     * Zákazník, který firmě napsal SMS a už dostal jednu zahájenou zprávu (představení má za sebou).
     *
     * @return array{person: string, room: string}
     */
    public static function introduced(Appointments $scene, string $name, string $phone, string $said = 'Dobrý den, kdy se můžete podívat?'): array
    {
        $person = People::create($scene->company, $name, $phone);
        $room = (string) Rooms::sms($scene->company, $phone, $said)->roomId;
        Outbound::send($scene->company, $room, new ReminderTemplate, InitiatedBy::Assistant);
        Outbound::dispatch((string) now('Europe/Prague')->addMinutes(5)->format('Y-m-d H:i'));

        return ['person' => $person, 'room' => $room];
    }

    /**
     * Volání `write_customer` na pokyn řemeslníka (odkaz na jeho poslední zprávu, která je až v čase volání); `$input`
     * přepíše nebo doplní argumenty, `null` argument odebere.
     *
     * @param  array<string, mixed>  $input
     * @return Closure(Prompt): Reply
     */
    public static function write(Appointments $scene, array $input, string $id = 'call_write'): Closure
    {
        return function () use ($scene, $input, $id): Reply {
            $said = TradesmanTurns::lastSaid($scene);
            $arguments = [...['topic' => 'messages', TradesmanWriting::MESSAGE_IDS => $said === '' ? null : [$said]], ...$input];

            return Reply::withToolCall(WriteCustomerTool::NAME, array_filter($arguments, fn (mixed $value) => $value !== null), id: $id);
        };
    }
}
