<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * Jediné místo, kde odchozí zpráva mění stav: ověří přechod podle §9.4
 * ({@see OutboundStatus::canMoveTo()}), posune verzi agregátu a zapíše událost. Volají ho
 * akce odchozích zpráv nad zprávou zamčenou do konce transakce.
 */
final class StatusChange
{
    /**
     * @param  array<string, mixed>  $changes  další sloupce zprávy, které se mění s přechodem
     * @param  string|null  $ask  otázka řemeslníkovi, kterou přechod zakládá (jméno modulu `WithdrawalQuestion`)
     * @param  string|null  $localDate  den firmy, za který převzetí počítalo strop (u stažení při převzetí)
     */
    public static function apply(ActionContext $context, RoomMessage $message, OutboundStatus $to, array $changes = [], ?string $ask = null, ?string $localDate = null): void
    {
        $from = $message->status ?? throw new LogicException("Zpráva {$message->id} není odchozí.");

        if (! $from->canMoveTo($to)) {
            throw new LogicException("Odchozí zpráva {$message->id} nesmí přejít z {$from->value} do {$to->value}.");
        }
        AggregateVersion::advance($message, $message->version);
        $message->fill(['status' => $to, ...$changes])->save();
        $context->record(MessageStatusChanged::class, $message->id, [
            'room_id' => $message->room_id,
            'author' => $message->author_kind->value,
            'status' => $to->value,
            'attempt' => $message->attempt,
            'reason' => $message->status_reason,
            'ask' => $ask,
            'local_date' => $localDate,
        ]);
    }

    /**
     * Stáhne zařazené odchozí zprávy z dotazu `$messages` (`OutboundStatus::Withdrawn` s důvodem `$reason`): zamkne je
     * a vezme jen ty, které ještě čekají ve frontě; co se už předává nebo odešlo, nechá být. Vrátí počet stažených.
     *
     * @param  Builder<RoomMessage>  $messages
     */
    public static function withdrawQueued(ActionContext $context, Builder $messages, string $reason): int
    {
        $queued = $messages->where('direction', MessageDirection::Outbound)->where('status', OutboundStatus::Queued)
            ->orderBy('id')->lock('for no key update')->get();
        foreach ($queued as $message) {
            self::apply($context, $message, OutboundStatus::Withdrawn, ['status_reason' => $reason]);
        }

        return $queued->count();
    }
}
