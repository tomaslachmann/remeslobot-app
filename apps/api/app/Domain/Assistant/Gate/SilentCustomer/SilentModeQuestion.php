<?php

namespace App\Domain\Assistant\Gate\SilentCustomer;

use App\Domain\Actions\Result;
use App\Domain\Assistant\Gate\WithdrawnReply\WithdrawnReplyCard;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Questions\ClosingNote;
use App\Domain\Rooms\Outbound\Questions\Notes\Cards\CardsClosedNote;
use App\Domain\Rooms\Outbound\Questions\WithdrawalQuestion;
use App\Domain\Rooms\RoomMessage;

/**
 * Dispečer zastavil zprávu, protože řemeslník mezitím zapnul „mluvím jen já“ ({@see ClaimMessage::SILENT_MODE}, #1175).
 * Rozhodnutí orchestrátora: u odpovědi se stažení chová jako krok brány {@see SilentCustomerStep} (#1071), modul leží
 * proto u něj. Druh zprávy rozhoduje to, odkud zpráva je (tah a volání pod jejím klíčem), ne `if` nad druhem:
 * - odpověď modelu z tahu zákazníka (volání `reply_customer` pod klíčem zprávy): tatáž karta `customer_reply` jako
 *   z brány, s tvrzeními volání ({@see WithdrawnReplyCard::card()}), a zákazník dostane šablonu předání;
 * - jiná zpráva tahu zákazníka (šablona „ověřím a ozvu se“ ke kartě, která z tahu už je): jen šablona předání;
 * - zpráva odjinud (zahajovaná zpráva Hlídače, připomínka, zpráva na pokyn řemeslníka): jen stažení. Bára v režimu
 *   sama nezahajuje a zákazník se na nic neptal.
 *
 * Šablona předání jde jen když karta, která k ní patří, opravdu je. Klíče a cestu drží {@see WithdrawnReplyCard}. Kartu
 * schválenou po vypnutí režimu příkaz pošle (rozhodnutí 2 v #182).
 */
final readonly class SilentModeQuestion implements WithdrawalQuestion
{
    /** Mezi klíčem zprávy a klíči karty a předání, které z ní vzniknou. */
    private const string INFIX = 'silent';

    public function __construct(private WithdrawnReplyCard $withdrawn) {}

    public function name(): string
    {
        return ClaimMessage::SILENT_MODE;
    }

    public function keyPrefix(string $messageId): string
    {
        return $this->withdrawn->keyPrefix($messageId, self::INFIX);
    }

    public function closingNote(RoomMessage $message): ClosingNote
    {
        return new CardsClosedNote;
    }

    public function ask(RoomMessage $message, int $attempt, ?string $reason, ?string $localDate): ?Result
    {
        $turn = $this->withdrawn->customerTurn($message);
        if ($turn === null) {
            return null;
        }
        $card = $this->withdrawn->card($turn, $message, self::INFIX);

        return $card !== null && ! $card->ok() ? $card : $this->withdrawn->template($turn, $message, self::INFIX, HandoffTemplate::NAME, $card);
    }
}
