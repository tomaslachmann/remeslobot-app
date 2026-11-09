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
 * Karta s odpovědí zákazníkovi z tahu nad místností (#802, #805): zákazník napíše do výlohy, tah
 * pro zákazníka připraví odpověď ke schválení a řemeslník kartu vyřídí. Konzumenti doběhnou, takže
 * výsledek karty je v rozhovoru toho, kdo ji vyřídil, a schválená odpověď ve frontě místnosti.
 */
final class CustomerReplyCards
{
    /**
     * @return array{card: string, room: string, input: string}
     */
    public static function decided(Company $company, string $userId, string $customerText, string $reply, string $decision = 'approve', string $phone = '+420731000111'): array
    {
        $person = People::create($company, 'Jan Novák', $phone);
        $received = Rooms::receive($company, new IncomingMessage('storefront', 'storefront', (string) Str::uuid7(), $customerText, senderPersonId: $person));
        $room = (string) $received->roomId;
        $input = (string) $received->messageId;
        $card = Proposals::id(Proposals::send($company, Proposals::make('approval', ['text' => 'Poslat odpověď?', 'command' => ['type' => 'customer_reply', 'input' => [
            'initiated_by' => 'reply', 'reply' => ['text' => $reply], 'reply_to_input_id' => $input,
        ]]], $room, turnId: Turns::finished($company, AssistantMode::Customer, $room))));
        self::drain();

        Proposals::answer($company, $userId, $card, ['decision' => $decision]);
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
