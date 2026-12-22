<?php

namespace Tests\Support\Assistant;

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Support\Facades\DB;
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
 * (dostal už jednu zahájenou zprávu), takže první volání nedostane větu o představení a karta vznikne napoprvé. Sdílí ji
 * i testy příjemce `write_customer` (`WriteCustomerRecipientTest`, `WriteCustomerUnnamedTest`).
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
        self::greeted($scene, $room);

        return ['person' => $person, 'room' => $room];
    }

    /** Zákazník místnosti `$room` dostane jednu zahájenou zprávu (připomínku), takže představení má za sebou. */
    public static function greeted(Appointments $scene, string $room): void
    {
        Outbound::send($scene->company, $room, new ReminderTemplate, InitiatedBy::Assistant);
        Outbound::dispatch((string) now('Europe/Prague')->addMinutes(5)->format('Y-m-d H:i'));
    }

    /** Doběhnou všechny následky (výsledky karet v rozhovoru, odchozí zprávy). */
    public static function drain(): void
    {
        do {
            $processed = app(EventConsumers::class)->run();
        } while ($processed > 0);
    }

    /**
     * Všechny karty firmy scény v pořadí vzniku, ať je vidět i otázka navíc.
     *
     * @return list<array<string, mixed>>
     */
    public static function cards(Appointments $scene): array
    {
        return CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->orderBy('created_at')->orderBy('id')->get()->map(fn (object $card) => (array) $card)->all());
    }

    /** Věta karty `$card` z {@see cards()}. @param array<string, mixed> $card */
    public static function cardText(array $card): string
    {
        return json_decode((string) $card['payload'], true, flags: JSON_THROW_ON_ERROR)['text'];
    }

    /**
     * Zprávy firmy scény, které Bára napsala, bez připomínek z přípravy ({@see greeted()}).
     *
     * @return list<RoomMessage>
     */
    public static function sent(Appointments $scene): array
    {
        return CompanyContext::run($scene->company->id, fn () => array_values(array_filter(
            RoomMessage::query()->where('direction', MessageDirection::Outbound)->orderBy('id')->get()->all(),
            fn (RoomMessage $message) => $message->template === null,
        )));
    }

    /** `person_id` kandidáta z posledního výsledku nástroje v `$prompt`, jehož kontakt obsahuje `$identifier`. */
    public static function candidate(Prompt $prompt, string $identifier): string
    {
        $candidates = json_decode(explode("\n\n", ReplyTurns::lastResult($prompt))[0], true, flags: JSON_THROW_ON_ERROR)['body']['candidates'];
        $chosen = array_values(array_filter($candidates, fn (array $candidate) => str_contains((string) $candidate['identifier'], $identifier)));
        expect($chosen)->toHaveCount(1);

        return $chosen[0]['person_id'];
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
