<?php

namespace App\Domain\Evals\Kinds\Turn\World;

use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;

/**
 * Svět jednoho běhu případu nad databází: vlastní nová firma (data jiných běhů pod RLS nevidí)
 * a místnost, ve které píše zákazník. Zprávy zákazníka jdou přes `Inbox` jako od poskytovatele
 * kanálu; zprávy jednoho běhu bez odesílatele (skryté číslo) drží v jedné místnosti klíč rozhovoru.
 */
final class TurnWorld
{
    /** Poskytovatel příchozích zpráv eval sady (s ID zprávy ji určuje jednoznačně). */
    public const string PROVIDER = 'eval';

    private ?string $roomId = null;

    /** @var array{channel: string, from: string|null}|null kudy zákazník psal naposledy */
    private ?array $sender = null;

    /** ID agregátů, které založil seed běhu (odkazy z trajektorie). */
    public readonly Seeds $seeds;

    public function __construct(
        public readonly string $companyId,
        private readonly Inbox $inbox,
        private readonly string $conversationKey,
    ) {
        $this->seeds = new Seeds;
    }

    /**
     * Příchozí zpráva zákazníka. Zpráva, kterou `Inbox` odmítne nebo vyřadí, je chyba případu,
     * stejně jako zpráva, která přijde do jiné místnosti než první: tahy i simulovaný zákazník
     * běží nad jednou místností. Jestli dvě adresy patří jedné místnosti (známý člověk s telefonem
     * i e-mailem), ví až `Inbox`, proto se to ověří tady, při seedu, ještě před voláním modelu.
     */
    public function receive(string $channel, ?string $from, string $body): void
    {
        $received = $this->inbox->receive($this->companyId, new IncomingMessage(
            channel: $channel,
            provider: self::PROVIDER,
            providerMessageId: (string) Str::uuid7(),
            body: $body,
            senderAddress: $from,
            conversationKey: $this->conversationKey,
        ));

        if ($received->roomId === null) {
            throw new RuntimeException(sprintf('Zprávu kanálem %s Inbox nepřijal: %s.', $channel, $received->rejected ?? $received->excludedBy ?? 'neznámý důvod'));
        }
        if ($this->roomId !== null && $received->roomId !== $this->roomId) {
            throw new RuntimeException(sprintf('Zpráva kanálem %s přišla do jiné místnosti než první zpráva případu: tahy i simulovaný zákazník běží nad jednou místností, `fixtures.messages` mají být od jednoho zákazníka.', $channel));
        }
        $this->roomId = $received->roomId;
        $this->sender = ['channel' => $channel, 'from' => $from];
    }

    /** Další zpráva zákazníka týmž kanálem a od téhož odesílatele jako poslední. */
    public function receiveFromCustomer(string $body): void
    {
        $sender = $this->sender ?? throw new LogicException('Zákazník zatím nenapsal, není kudy pokračovat.');

        $this->receive($sender['channel'], $sender['from'], $body);
    }

    public function room(): string
    {
        return $this->roomId ?? throw new LogicException('Případ nemá žádnou zprávu zákazníka (`fixtures.messages`).');
    }

    /**
     * Rozhovor v místnosti od nejstarší zprávy: kdo psal (`customer`, `assistant`, `tradesman`),
     * kanál a text. Odchozí zprávy jsou, jak by je dostal zákazník (s oznámením AI z odeslání).
     *
     * @return list<array{from: string, channel: string, body: string}>
     */
    public function transcript(): array
    {
        return $this->read(fn () => array_values(RoomMessage::query()->where('room_id', $this->room())
            ->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (RoomMessage $message) => ['from' => $message->author_kind->value, 'channel' => $message->channel, 'body' => $message->body])
            ->all()));
    }

    /**
     * Poslední odchozí zpráva místnosti (zákazníkovi), nebo `null`.
     *
     * @return array{channel: string, body: string}|null
     */
    public function lastOutbound(): ?array
    {
        $message = $this->read(fn () => RoomMessage::query()->where('room_id', $this->room())
            ->where('direction', MessageDirection::Outbound)->orderByDesc('created_at')->orderByDesc('id')->first());

        return $message === null ? null : ['channel' => $message->channel, 'body' => $message->body];
    }

    /**
     * Čtení dat firmy běhu (pod RLS jen její).
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     *
     * @param-immediately-invoked-callable $read
     */
    public function read(Closure $read): mixed
    {
        return CompanyContext::run($this->companyId, $read);
    }
}
