<?php

namespace Tests\Support\Conversation;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\IncomingMessage;
use Illuminate\Support\Str;
use Tests\Support\Assistant\Turns;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/**
 * Karta s odpovědí zákazníkovi nad místností (#802, #805): zákazník napíše do výlohy, Bára připraví
 * odpověď ke schválení a řemeslník kartu vyřídí. Výchozí je odpověď z tahu pro zákazníka; nadiktovaná
 * zpráva (`$userId` jako vlastník rozhovoru) vzniká v tahu nad jeho rozhovorem a na zprávu zákazníka
 * neodkazuje. Konzumenti doběhnou, takže výsledek karty je v rozhovoru toho, kdo ji vyřídil.
 */
final class CustomerReplyCards
{
    /**
     * @return array{card: string, room: string, input: string}
     */
    public static function decided(Company $company, string $userId, string $customerText, string $reply, string $decision = 'approve', string $phone = '+420731000111', ?string $dictatedBy = null): array
    {
        $raised = self::raised($company, $customerText, $reply, $phone, $dictatedBy);
        Proposals::answer($company, $userId, $raised['card'], ['decision' => $decision]);
        self::drain();

        return $raised;
    }

    /**
     * Karta čeká na řemeslníka. Tvrzení `$claims` ověří až schválení.
     *
     * @param  list<array<string, mixed>>  $claims
     * @return array{card: string, room: string, input: string}
     */
    public static function raised(Company $company, string $customerText, string $reply, string $phone = '+420731000111', ?string $dictatedBy = null, array $claims = []): array
    {
        $person = People::create($company, 'Jan Novák', $phone);
        $received = Rooms::receive($company, new IncomingMessage('storefront', 'storefront', (string) Str::uuid7(), $customerText, senderPersonId: $person));
        $room = (string) $received->roomId;
        $input = (string) $received->messageId;
        $turn = $dictatedBy === null
            ? Turns::finished($company, AssistantMode::Customer, $room)
            : Turns::finished($company, AssistantMode::Tradesman, $dictatedBy, 'conversation');
        $command = $dictatedBy === null
            ? ['initiated_by' => 'reply', 'reply' => ['text' => $reply, ...($claims === [] ? [] : ['claims' => $claims])], 'reply_to_input_id' => $input]
            : ['initiated_by' => 'tradesman', 'reply' => ['text' => $reply], 'reply_to_input_id' => null];
        $card = Proposals::id(Proposals::send($company, Proposals::make('approval', ['text' => 'Poslat odpověď?', 'command' => ['type' => 'customer_reply', 'input' => $command]], $room, turnId: $turn)));
        self::drain();

        return ['card' => $card, 'room' => $room, 'input' => $input];
    }

    public static function drain(): void
    {
        do {
            $processed = app(EventConsumers::class)->run();
        } while ($processed > 0);
    }
}
