<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Unsent;

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\TurnNotice;
use App\Domain\Events\Consumer;
use App\Domain\Events\EventLog;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Events\ProposalRaised;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Informing\AlwaysAlert;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\Outbound\FirstContact\FirstContact;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Questions\AskTradesman;
use App\Domain\Rooms\Outbound\Questions\WithdrawalQuestions;
use App\Domain\Rooms\RoomMessage;

/**
 * Odpověď, o které řemeslník dostal „Zákazníkovi jsem rovnou odpověděla“ ({@see ReplyCustomerTool}, „proveď a oznam“),
 * k zákazníkovi nakonec nedošla (#1614): odchozí zprávy ji přijaly, ale dispečer ji pak stáhl (řemeslník mezitím zapnul
 * „mluvím jen já“, strop, přeověření) nebo ji kanál odmítl. Řemeslník dostane druhé oznámení, že nedošla, ať to první
 * nezůstane nepravdivé. Zprávu, kterou vrátil řemeslník sám ({@see OutboundStatus::retracted()}), neoznamuje: ví o ní.
 *
 * Které oznámení ke zprávě patří, pozná podle klíče: oznámení z volání má klíč odvozený z klíče volání
 * ({@see TurnNotice}, {@see TurnKey::notice()}) a odpověď z volání jde pod klíčem volání; podle druhu zprávy se nevětví.
 * TODO(#1281): párování podle tvaru klíče platí, dokud oznámení z volání dostává jen odpověď; až ho dostane i
 * `write_customer` (zprávu posílá pod klíčem volání), text „moje odpověď“ u zprávy, kterou Bára zahájila sama, sedět nebude.
 *
 * Bez prvního oznámení (nebo když ho Bára mezitím stáhla) se nic neoznamuje. První oznámení, které podle dohody zůstalo jen
 * v deníku, řemeslník neviděl, druhé ale uslyší i tak: odpověď zákazníkovi Bára převzala a nedokončila ji (#2539). Když stažení založilo ke zprávě kartu (modul otázky z `ask` události, u „mluvím jen já“ karta s toutéž
 * odpovědí), řekne mu to karta sama a druhé oznámení nevznikne (rozhodnutí orchestrátora k #1614); pozdější
 * nedoručení téže zprávy (po „Poslat i tak?“) kartu nemá a oznámí se.
 *
 * Rozhoduje pozdější ze dvou událostí, takže na pořadí nezáleží: změna stavu zprávy najde oznámení, které už je, a
 * založení oznámení najde zprávu, která už nedošla (obnovený tah po pádu mezi zařazením a oznámením, vrácení přiřazení
 * mezi předáním a oznámením). Druhé oznámení je nad subjektem prvního a má klíč z jeho klíče: opakované zpracování ani
 * obě cesty ho nezdvojí. Konzument logu, takže i po pádu workeru.
 *
 * Odpověď staženou výmazem člověka (#1569) neoznamuje: o výmazu řemeslník rozhodl sám a její text už neexistuje.
 */
final readonly class UnsentReplyNotice implements Consumer
{
    public const string TEXT = 'Zákazníkovi nakonec nedošla moje odpověď: „%s“';

    public function __construct(
        private Proposals $proposals,
        private EventLog $log,
        private WithdrawalQuestions $questions,
        private FirstContact $firstContact,
    ) {}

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
        $change = $this->change($event);
        if ($change === null || ! self::unsent($change->payload['status'] ?? null) || ($change->payload['reason'] ?? null) === UnmergedPerson::ERASED) {
            return;
        }
        $message = RoomMessage::query()->find($change->aggregateId);
        $key = $message?->idempotency_key;
        $told = is_string($key) ? Proposal::query()->where('type', NoticeType::NAME)->where('idempotency_key', TurnKey::notice($key))
            ->where('status', '!=', ProposalStatus::Withdrawn->value)->first() : null;

        if ($message === null || ! is_string($key) || $told === null || $this->carded($change, $message)) {
            return;
        }
        $correction = self::key($key);
        RaisedProposal::require(
            $this->proposals->raise(Actor::assistant($event->companyId), new RaiseProposal(NoticeType::NAME, $told->subject_type, $told->subject_id, ['text' => sprintf(self::TEXT, $this->quote($message))], $correction, about: About::always(AlwaysAlert::UnfinishedTask))),
            "Oznámení o odpovědi, která nedošla ({$correction})",
        );
    }

    /**
     * Zprávy z `$messages`, o kterých řemeslník už dostal tohle oznámení (a nikdo ho nestáhl), podle ID zprávy: složka
     * nedoručených zpráv je označí, ať mu je Bára neoznamuje podruhé (review #2070 S4). Čte ve firmě volajícího.
     *
     * @param  list<RoomMessage>  $messages
     * @return array<string, true>
     */
    public static function told(array $messages): array
    {
        $keys = [];
        foreach ($messages as $message) {
            if (is_string($message->idempotency_key)) {
                $keys[self::key($message->idempotency_key)] = $message->id;
            }
        }
        $raised = $keys === [] ? [] : Proposal::query()->where('type', NoticeType::NAME)->whereIn('idempotency_key', array_keys($keys))
            ->where('status', '!=', ProposalStatus::Withdrawn->value)->pluck('idempotency_key')->all();
        $told = [];
        foreach ($raised as $raisedKey) {
            if (is_string($raisedKey) && isset($keys[$raisedKey])) {
                $told[$keys[$raisedKey]] = true;
            }
        }

        return $told;
    }

    /** Klíč oznámení „nedošla“ ke zprávě pod klíčem volání `$messageKey`: z klíče prvního oznámení ({@see TurnKey::notice()}). */
    public static function key(string $messageKey): string
    {
        return TurnKey::notice($messageKey).':unsent';
    }

    /**
     * Změna stavu zprávy, o kterou jde: sama událost, nebo u založeného oznámení z volání poslední změna stavu zprávy
     * pod klíčem toho volání; jinak `null`.
     */
    private function change(StoredEvent $event): ?StoredEvent
    {
        if ($event->is(MessageStatusChanged::class)) {
            return $event;
        }
        $noticeKey = $event->is(ProposalRaised::class)
            ? Proposal::query()->whereKey($event->aggregateId)->where('type', NoticeType::NAME)->value('idempotency_key') : null;
        $callKey = is_string($noticeKey) ? TurnKey::noticedCall($noticeKey) : null;
        $messageId = $callKey === null ? null : RoomMessage::query()->where('idempotency_key', $callKey)->value('id');

        return is_string($messageId) ? $this->log->latest(MessageStatusChanged::class, $messageId) : null;
    }

    /**
     * Založila změna stavu `$change` ke zprávě kartu pro řemeslníka, která pořád platí? Kartu zakládá {@see AskTradesman}
     * nad toutéž událostí a běží dřív (modul místností je v `bootstrap/providers.php` před asistentem); karty najde podle
     * klíče z modulu otázky jako vrácení přiřazení. Když otázka ještě nevznikla (konzument otázek je pro firmu odložený),
     * oznámení vznikne: řemeslník dostane o zprávu víc, ne nepravdu.
     */
    private function carded(StoredEvent $change, RoomMessage $message): bool
    {
        $ask = $change->payload['ask'] ?? null;
        $question = is_string($ask) ? $this->questions->find($ask) : null;

        return $question !== null && Proposal::query()->where('idempotency_key', 'like', $question->keyPrefix($message->id).'%')
            ->where('status', '!=', ProposalStatus::Withdrawn->value)->exists();
    }

    /**
     * Text odpovědi, jak ho citovalo první oznámení (text odpovědi po kontrole, se kterým se zpráva zařadila): tělo zprávy
     * bez představení AI, které jí přidalo až převzetí ({@see FirstContact::withoutDisclosure()}).
     */
    private function quote(RoomMessage $message): string
    {
        return $this->firstContact->withoutDisclosure($message);
    }

    /** Zpráva k zákazníkovi nedošla a nedojde, a nevrátil ji řemeslník sám. */
    private static function unsent(mixed $status): bool
    {
        $unsent = array_udiff(OutboundStatus::dropped(), OutboundStatus::retracted(), fn (OutboundStatus $a, OutboundStatus $b) => strcmp($a->value, $b->value));

        return is_string($status) && in_array(OutboundStatus::tryFrom($status), $unsent, true);
    }
}
