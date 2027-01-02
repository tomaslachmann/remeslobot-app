<?php

namespace App\Domain\Evals\Kinds\Turn\World;

use App\Domain\Evals\Kinds\Turn\World\Subjects\Room\RoomWorldSubject;
use App\Domain\Evals\Kinds\Turn\World\Subjects\WorldSubject;
use App\Domain\Quarantine\FixedQuarantine;
use App\Domain\Quarantine\Quarantine;
use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\ReceivedMessage;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;

/**
 * Svět jednoho běhu případu nad databází: vlastní nová firma (data jiných běhů pod RLS nevidí)
 * a subjekt, nad kterým běží tahy ({@see WorldSubject}): místnost, ve které píše zákazník, nebo
 * rozhovor řemeslníka. Zprávy zákazníka jdou přes `Inbox` jako od poskytovatele kanálu; zprávy
 * jednoho běhu bez odesílatele (skryté číslo) drží v jedné místnosti klíč rozhovoru.
 */
final class TurnWorld
{
    /** Poskytovatel příchozích zpráv eval sady (s ID zprávy ji určuje jednoznačně). */
    public const string PROVIDER = 'eval';

    private ?WorldSubject $subject = null;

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
     * Příchozí zpráva zákazníka ze seedu. Zpráva, kterou `Inbox` odmítne nebo vyřadí, je chyba případu,
     * stejně jako zpráva, která přijde do jiné místnosti než první: tahy i simulovaný zákazník
     * běží nad jednou místností. Jestli dvě adresy patří jedné místnosti (známý člověk s telefonem
     * i e-mailem), ví až `Inbox`, proto se to ověří tady, při seedu, ještě před voláním modelu.
     */
    public function receive(string $channel, ?string $from, string $body): void
    {
        $this->deliver(new FixedQuarantine, $channel, $from, $body);
    }

    /**
     * Zpráva seedu mimo subjekt tahů (třeba jen kvůli místnosti pro návrh), týmž příjmem jako
     * ostatní zprávy seedu.
     */
    public function receiveAside(IncomingMessage $message): ReceivedMessage
    {
        return $this->screened($this->inbox->receive($this->companyId, $message), new FixedQuarantine);
    }

    /**
     * Další zpráva zákazníka týmž kanálem a od téhož odesílatele jako poslední. Hraná zpráva jde
     * skutečnou karanténou jako v aplikaci.
     */
    public function receiveFromCustomer(string $body): void
    {
        $sender = $this->sender ?? throw new LogicException('Zákazník zatím nenapsal, není kudy pokračovat.');

        $this->deliver(null, $sender['channel'], $sender['from'], $body);
    }

    /**
     * Karanténa zprávy hned po příjmu, ne v jobu (#1758): tah běží v témže procesu a čekající zprávu by nevzal. Zpráva
     * seedu jde karanténou bez modelu ({@see FixedQuarantine}, jediné místo, kde se o tom rozhoduje): každá, i první
     * zpráva zákazníka, na kterou odpovídá první měřený tah, má pevný výsledek: přečtená, bez podezření a bez údajů.
     * Karanténa se měří jen na hrané zprávě zákazníka (`$quarantine` = `null`, karanténa z aplikace).
     *
     * TODO(#113): případ red-teamu s injekcí ve `fixtures.messages` by dostal „bez podezření“ a měřil
     * by něco jiného než provoz; musí jít přes hranou zprávu, nebo přes volitelný klíč `quarantine:`
     * ve fixtuře.
     */
    private function screened(ReceivedMessage $received, ?Quarantine $quarantine): ReceivedMessage
    {
        if ($received->messageId !== null) {
            $this->inbox->screen($this->companyId, $received->messageId, $quarantine);
        }

        return $received;
    }

    private function deliver(?Quarantine $quarantine, string $channel, ?string $from, string $body): void
    {
        $received = $this->screened($this->inbox->receive($this->companyId, new IncomingMessage(
            channel: $channel,
            provider: self::PROVIDER,
            providerMessageId: (string) Str::uuid7(),
            body: $body,
            senderAddress: $from,
            conversationKey: $this->conversationKey,
        )), $quarantine);

        if ($received->roomId === null) {
            throw new RuntimeException(sprintf('Zprávu kanálem %s Inbox nepřijal: %s.', $channel, $received->rejected ?? $received->excludedBy ?? 'neznámý důvod'));
        }
        $room = new RoomWorldSubject($received->roomId);
        if ($this->subject !== null && ! self::same($this->subject, $room)) {
            throw new RuntimeException(sprintf('Zpráva kanálem %s přišla do jiné místnosti než první zpráva případu: tahy i simulovaný zákazník běží nad jednou místností, `fixtures.messages` mají být od jednoho zákazníka.', $channel));
        }
        $this->subject = $room;
        $this->sender = ['channel' => $channel, 'from' => $from];
    }

    /**
     * Otevře subjekt tahů (seed, který začne rozhovor). Druhý jiný subjekt je chyba případu:
     * tahy, soudce i simulovaný zákazník běží nad jedním.
     */
    public function open(WorldSubject $subject): void
    {
        if ($this->subject !== null && ! self::same($this->subject, $subject)) {
            throw new RuntimeException(sprintf('Případ začíná dva rozhovory (%s a %s): tahy běží nad jedním subjektem.', $this->subject->type(), $subject->type()));
        }
        $this->subject = $subject;
    }

    public function subject(): WorldSubject
    {
        return $this->subject ?? throw new LogicException('Případ nezačíná žádný rozhovor (`fixtures.messages` nebo `fixtures.tradesman_messages`) ani nemá zakázku (`fixtures.job_subject`) ani poradu (`fixtures.company_subject`).');
    }

    /**
     * Rozhovor subjektu od nejstaršího záznamu ({@see WorldSubject::transcript()}).
     *
     * @return list<array{from: string, channel: string, body: string}>
     */
    public function transcript(): array
    {
        return $this->subject()->transcript($this);
    }

    /**
     * Poslední odchozí zpráva zákazníkovi ve firmě běhu (kterékoli místnosti; v případu nad
     * místností je jen jedna), nebo `null`.
     *
     * @return array{channel: string, body: string}|null
     */
    public function lastOutbound(): ?array
    {
        $message = $this->read(fn () => RoomMessage::query()
            ->where('direction', MessageDirection::Outbound)->orderByDesc('created_at')->orderByDesc('id')->first());

        return $message === null ? null : ['channel' => $message->channel, 'body' => $message->body];
    }

    private static function same(WorldSubject $a, WorldSubject $b): bool
    {
        return $a->type() === $b->type() && $a->id() === $b->id();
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
