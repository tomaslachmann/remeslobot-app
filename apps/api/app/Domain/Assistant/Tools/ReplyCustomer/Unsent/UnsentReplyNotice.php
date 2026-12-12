<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Unsent;

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\TurnNotice;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;

/**
 * Odpověď, o které řemeslník dostal „Zákazníkovi jsem rovnou odpověděla“ ({@see ReplyCustomerTool}, „proveď a oznam“),
 * k zákazníkovi nakonec nedošla (#1614): odchozí zprávy ji přijaly, ale dispečer ji pak stáhl (řemeslník mezitím zapnul
 * „mluvím jen já“, strop, přeověření) nebo ji kanál odmítl. Řemeslník dostane druhé oznámení, že nedošla, ať to první
 * nezůstane nepravdivé. Zprávu, kterou vrátil řemeslník sám ({@see OutboundStatus::retracted()}), neoznamuje: ví o ní.
 *
 * Které oznámení ke zprávě patří, pozná podle klíče: oznámení z volání má klíč odvozený z klíče volání
 * ({@see TurnNotice}, {@see TurnKey::notice()}) a odpověď z volání jde pod klíčem volání; podle druhu zprávy se nevětví.
 * Bez prvního oznámení (nebo když ho Bára mezitím stáhla) se nic neoznamuje: řemeslník o odeslání neví, není co
 * opravovat. Druhé oznámení je nad subjektem prvního a má klíč z jeho klíče: opakované zpracování ho nezdvojí.
 * Konzument logu, takže i po pádu workeru.
 */
final readonly class UnsentReplyNotice implements Consumer
{
    public const string TEXT = 'Zákazníkovi nakonec nedošla moje odpověď: „%s“';

    public function __construct(private Proposals $proposals) {}

    public function name(): string
    {
        return 'assistant.unsent_reply_notice';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(MessageStatusChanged::class) || ! self::unsent($event->payload['status'] ?? null)) {
            return;
        }
        $message = RoomMessage::query()->find($event->aggregateId);
        $key = $message?->idempotency_key;
        $told = is_string($key) ? Proposal::query()->where('type', NoticeType::NAME)->where('idempotency_key', TurnKey::notice($key))
            ->where('status', '!=', ProposalStatus::Withdrawn->value)->first() : null;

        if ($message === null || $told === null) {
            return;
        }
        $correction = "{$told->idempotency_key}:unsent";
        RaisedProposal::require(
            $this->proposals->raise(Actor::assistant($event->companyId), new RaiseProposal(NoticeType::NAME, $told->subject_type, $told->subject_id, ['text' => sprintf(self::TEXT, $message->body)], $correction)),
            "Oznámení o odpovědi, která nedošla ({$correction})",
        );
    }

    /** Zpráva k zákazníkovi nedošla a nedojde, a nevrátil ji řemeslník sám. */
    private static function unsent(mixed $status): bool
    {
        $unsent = array_udiff(OutboundStatus::dropped(), OutboundStatus::retracted(), fn (OutboundStatus $a, OutboundStatus $b) => strcmp($a->value, $b->value));

        return is_string($status) && in_array(OutboundStatus::tryFrom($status), $unsent, true);
    }
}
