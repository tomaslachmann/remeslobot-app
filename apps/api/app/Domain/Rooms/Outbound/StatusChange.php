<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\RoomMessage;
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
            'status' => $to->value,
            'attempt' => $message->attempt,
            'reason' => $message->status_reason,
            'ask' => $ask,
            'local_date' => $localDate,
        ]);
    }
}
