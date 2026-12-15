<?php

namespace App\Domain\Assistant\Gate\SilentCustomer;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Ai\Canonical\UnsupportedFormatVersion;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Propose\SupersedingApproval;
use App\Domain\Assistant\FollowUp\LeftWaiting\CustomerLeftWaiting;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Internal\TurnRestore;
use App\Domain\Assistant\Modes\Customer\CustomerDelivery;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Questions\ClosingNote;
use App\Domain\Rooms\Outbound\Questions\Notes\Cards\CardsClosedNote;
use App\Domain\Rooms\Outbound\Questions\WithdrawalQuestion;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Dispečer zastavil zprávu, protože řemeslník mezitím zapnul „mluvím jen já“ ({@see ClaimMessage::SILENT_MODE}, #1175).
 * Rozhodnutí orchestrátora: u odpovědi se stažení chová jako krok brány {@see SilentCustomerStep} (#1071), modul leží
 * proto u něj. Druh zprávy rozhoduje to, odkud zpráva je (tah a volání pod jejím klíčem), ne `if` nad druhem:
 * - odpověď modelu z tahu zákazníka (volání `reply_customer` pod klíčem zprávy): tatáž karta `customer_reply` jako
 *   z brány, s tvrzeními volání ({@see ReplyCustomerTool::cardFor()}), a zákazník dostane šablonu předání;
 * - jiná zpráva tahu zákazníka (šablona „ověřím a ozvu se“ ke kartě, která z tahu už je): jen šablona předání;
 * - zpráva odjinud (zahajovaná zpráva Hlídače, připomínka, zpráva na pokyn řemeslníka): jen stažení. Bára v režimu
 *   sama nezahajuje a zákazník se na nic neptal.
 *
 * Šablona předání jde stejnou cestou jako v tahu ({@see CustomerDelivery::send()}) jako odpověď na vstup, na který zpráva
 * odpovídala, a jen když karta, která k ní patří, opravdu je. Klíče jsou z klíče zprávy (začíná klíčem tahu, takže
 * předání pozná i {@see CustomerLeftWaiting}); opakované zpracování druhou kartu ani šablonu nepošle. Kartu schválenou
 * po vypnutí režimu příkaz pošle (rozhodnutí 2 v #182).
 */
final readonly class SilentModeQuestion implements WithdrawalQuestion
{
    public function __construct(
        private SupersedingApproval $cards,
        private TurnOrigins $origins,
        private TurnRestore $restore,
        private ReplyCustomerTool $reply,
        private CustomerDelivery $delivery,
    ) {}

    public function name(): string
    {
        return ClaimMessage::SILENT_MODE;
    }

    /** Karta i předání mají klíč z klíče zprávy ({@see prefix()}); zpráva bez klíče otázku nemá a prefix nenajde nic. */
    public function keyPrefix(string $messageId): string
    {
        $key = RoomMessage::query()->whereKey($messageId)->value('idempotency_key');

        return is_string($key) ? self::prefix($key) : "outbound:silent:{$messageId}:";
    }

    public function closingNote(RoomMessage $message): ClosingNote
    {
        return new CardsClosedNote;
    }

    public function ask(RoomMessage $message, int $attempt, ?string $reason, ?string $localDate): ?Result
    {
        $key = (string) $message->idempotency_key;
        $turnId = TurnKey::turnId($key);
        $replyTo = $message->reply_to_id;
        $turn = $turnId === null || ! $this->origins->fromCustomer($turnId) ? null : TurnRecord::query()->find($turnId)?->turn();

        if ($turn === null || $replyTo === null) {
            return null;
        }
        $actor = Actor::assistant($message->company_id);
        $card = $this->card($turn, $actor, $key, $message->body);

        if ($card !== null && ! $card->ok()) {
            Log::warning('Kartu k odpovědi zastavené režimem „mluvím jen já“ se nepodařilo založit, zákazník předání nedostane.', ['message_id' => $message->id, 'code' => $card->data['code'] ?? null, 'reason' => $card->reason]);

            return $card;
        }
        $sent = $this->delivery->send($actor, $turn, HandoffTemplate::NAME, self::prefix($key).'handoff', $replyTo);

        if (! $sent->ok()) {
            Log::warning('Odchozí zprávy odmítly šablonu předání ke zprávě zastavené režimem „mluvím jen já“.', ['message_id' => $message->id, 'code' => $sent->data['code'] ?? null, 'reason' => $sent->reason]);
        }

        return $card ?? $sent;
    }

    /** Začátek klíčů karty a předání ke zprávě s klíčem `$key`: začíná klíčem tahu, takže předání pozná i {@see CustomerLeftWaiting}. */
    private static function prefix(string $key): string
    {
        return "{$key}:silent_";
    }

    /**
     * Karta s odpovědí z volání `reply_customer` pod klíčem zprávy `$key`; `null`, když zpráva odpovědí z volání není.
     * Volání, které nejde obnovit, kartu nezaloží a vrátí odmítnutí: tvrzení by při schválení nešla ověřit.
     */
    private function card(AssistantTurn $turn, Actor $actor, string $key, string $text): ?Result
    {
        try {
            $call = $this->restore->callUnder($turn, $key, ReplyCustomerTool::NAME);
        } catch (InvalidArgumentException|ModelNotFoundException|UnsupportedFormatVersion $e) {
            return new Result(Outcome::Rejected, null, ['code' => 'call_unavailable'], $e->getMessage());
        }
        if ($call === null) {
            return null;
        }
        $run = new ToolRun($turn, self::prefix($key).'card', $actor);

        // Tatáž karta jako z brány, i s nahrazením starší čekající odpovědi (#1990); opakované zpracování vrátí uloženou.
        return $this->cards->raised($actor, $run->idempotencyKey) ?? $this->cards->raise($actor, $run->approval($call, $this->reply->cardFor($turn, $call, $text)));
    }
}
