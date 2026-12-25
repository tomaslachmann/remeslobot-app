<?php

namespace App\Domain\Assistant\Gate\WithdrawnReply;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Ai\Canonical\UnsupportedFormatVersion;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FollowUp\LeftWaiting\CustomerLeftWaiting;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Internal\TurnRestore;
use App\Domain\Assistant\Modes\Customer\CustomerDelivery;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Rooms\Outbound\Questions\WithdrawalQuestion;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Odpověď z tahu zákazníka, kterou dispečer zastavil, jako tatáž karta `customer_reply`, jakou by založila brána, a šablona,
 * kterou zákazník mezitím dostane (#1175). Společné otázkám ({@see WithdrawalQuestion}) kroků brány, které odpověď
 * posílají na kartu; kterou šablonu a kdy, ví otázka.
 *
 * Klíče jsou z klíče zprávy a `$infix` otázky: začínají klíčem tahu, takže šablonu pozná i {@see CustomerLeftWaiting}, a
 * opakované zpracování druhou kartu ani šablonu nepošle.
 */
final readonly class WithdrawnReplyCard
{
    public function __construct(
        private Proposals $proposals,
        private TurnOrigins $origins,
        private TurnRestore $restore,
        private ReplyCustomerTool $reply,
        private CustomerDelivery $delivery,
    ) {}

    /** Začátek klíčů karty a šablony ke zprávě; zpráva bez klíče otázku nemá a prefix nenajde nic. */
    public function keyPrefix(string $messageId, string $infix): string
    {
        $key = RoomMessage::query()->whereKey($messageId)->value('idempotency_key');

        return is_string($key) ? self::prefix($key, $infix) : "outbound:{$infix}:{$messageId}:";
    }

    /** Tah zákazníka, ze kterého zpráva odpovídá; `null` u zprávy odjinud (Hlídač, připomínka, pokyn řemeslníka). */
    public function customerTurn(RoomMessage $message): ?AssistantTurn
    {
        $turnId = TurnKey::turnId((string) $message->idempotency_key);

        return $turnId === null || $message->reply_to_id === null || ! $this->origins->fromCustomer($turnId) ? null : TurnRecord::query()->find($turnId)?->turn();
    }

    /**
     * Karta s odpovědí z volání `reply_customer` pod klíčem zprávy; `null`, když zpráva odpovědí z volání není.
     * Volání, které nejde obnovit, kartu nezaloží a vrátí odmítnutí: tvrzení by při schválení nešla ověřit.
     */
    public function card(AssistantTurn $turn, RoomMessage $message, string $infix): ?Result
    {
        $key = (string) $message->idempotency_key;
        $actor = Actor::assistant($message->company_id);
        try {
            $call = $this->restore->callUnder($turn, $key, ReplyCustomerTool::NAME);
        } catch (InvalidArgumentException|ModelNotFoundException|UnsupportedFormatVersion $e) {
            return self::logged(new Result(Outcome::Rejected, null, ['code' => 'call_unavailable'], $e->getMessage()), $message, $infix);
        }
        if ($call === null) {
            return null;
        }
        $run = new ToolRun($turn, self::prefix($key, $infix).'card', $actor);

        return self::logged($this->proposals->raise($actor, $run->approval($call, $this->reply->cardFor($turn, $call, $message->body, $message->claims ?? []))), $message, $infix);
    }

    /**
     * Šablona `$template` stejnou cestou jako v tahu ({@see CustomerDelivery::send()}), jako odpověď na vstup, na který
     * zpráva odpovídala; vrátí výsledek karty `$card`, bez ní výsledek šablony.
     */
    public function template(AssistantTurn $turn, RoomMessage $message, string $infix, string $template, ?Result $card): Result
    {
        $sent = $this->delivery->send(Actor::assistant($message->company_id), $turn, $template, self::prefix((string) $message->idempotency_key, $infix).'template', (string) $message->reply_to_id);
        if (! $sent->ok()) {
            Log::warning('Odchozí zprávy odmítly šablonu k zastavené odpovědi.', ['message_id' => $message->id, 'question' => $infix, 'code' => $sent->data['code'] ?? null, 'reason' => $sent->reason]);
        }

        return $card ?? $sent;
    }

    private static function logged(Result $card, RoomMessage $message, string $infix): Result
    {
        if (! $card->ok()) {
            Log::warning('Kartu k zastavené odpovědi se nepodařilo založit, zákazník šablonu k ní nedostane.', ['message_id' => $message->id, 'question' => $infix, 'code' => $card->data['code'] ?? null, 'reason' => $card->reason]);
        }

        return $card;
    }

    private static function prefix(string $key, string $infix): string
    {
        return "{$key}:{$infix}_";
    }
}
