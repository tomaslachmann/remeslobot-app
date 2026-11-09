<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Rooms\CustomerMessages\CustomerMessages;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;

/**
 * Co po schválení karty zákazníkovi odešlo (#805): odchozí zpráva, kterou řemeslník schválil návrhem
 * (`proposal_id`), jedním dotazem pro celý výtah. Text je zkrácený na {@see self::MAX_LENGTH} znaků,
 * celá zpráva je v historii místnosti. Stav říká, jestli opravdu odešla, nebo teprve čeká (okno na
 * vrácení, tiché hodiny). Čte ve firmě z `CompanyContext::run()` (RLS): zpráva jiné firmy tu není.
 */
final readonly class ApprovedMessages
{
    /** Kolik znaků odeslaného textu nese kontext rozhovoru s řemeslníkem (#802, rozbor Fable). */
    public const int MAX_LENGTH = 300;

    /**
     * Nejnovější odchozí zpráva každého návrhu z `$proposalIds`.
     *
     * @param  list<string>  $proposalIds  malými písmeny, jak je vrací databáze
     * @return array<string, array{room_id: string, channel: string, text: string, truncated: bool, status: string|null, reply_to_id: string|null}> podle ID návrhu; návrh bez zprávy chybí
     */
    public function ofProposals(array $proposalIds): array
    {
        if ($proposalIds === []) {
            return [];
        }
        $messages = [];
        $query = RoomMessage::query()->whereIn('proposal_id', $proposalIds)->where('direction', MessageDirection::Outbound->value)->orderBy('created_at')->orderBy('id');
        foreach ($query->get() as $message) {
            $text = CustomerMessages::shortened($message->body, self::MAX_LENGTH);
            $messages[(string) $message->proposal_id] = [
                'room_id' => $message->room_id,
                'channel' => $message->channel,
                'text' => $text,
                'truncated' => $text !== $message->body,
                'status' => $message->status?->value,
                'reply_to_id' => $message->reply_to_id,
            ];
        }

        return $messages;
    }
}
