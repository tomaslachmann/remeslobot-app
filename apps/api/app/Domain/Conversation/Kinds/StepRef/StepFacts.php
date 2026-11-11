<?php

namespace App\Domain\Conversation\Kinds\StepRef;

use App\Domain\Conversation\ConversationEntry;
use App\Domain\People\Person;
use App\Domain\Rooms\Outbound\ApprovedMessages;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Steps\AssistantStep;

/**
 * Krok parťáka jako data pro model (#291): druh kroku, jeho výsledek (stav, důvod, nástroj) a u zprávy
 * zákazníkovi, komu a čím odešla a co v ní stálo (text zkrácený jako u schválené odpovědi). Bára tak ví, co sama poslala nebo zahodila. ID zprávy
 * a místnosti model nepotřebuje. Kroky, zprávy i zákazníci se čtou najednou; čte ve firmě z kontextu
 * volajícího.
 */
final readonly class StepFacts
{
    /** Pole výsledku kroku, která model nepotřebuje. */
    private const array HIDDEN = ['message_id' => true, 'room_id' => true];

    /**
     * @param  list<ConversationEntry>  $entries
     * @return array<string, array{step: array<string, mixed>}> podle ID záznamu
     */
    public function of(array $entries): array
    {
        $stepIds = array_values(array_unique(array_filter(array_map(fn (ConversationEntry $entry) => $entry->step_id, $entries))));
        $steps = $stepIds === [] ? [] : AssistantStep::query()->whereKey($stepIds)->get()->keyBy('id')->all();
        $messageIds = array_values(array_filter(array_map(fn (AssistantStep $step) => $step->result['message_id'] ?? null, $steps), is_string(...)));
        $messages = $messageIds === [] ? [] : RoomMessage::query()->whereKey($messageIds)->get()->keyBy('id')->all();
        $rooms = RoomCustomer::ofRooms(array_values(array_unique(array_map(fn (RoomMessage $message) => $message->room_id, $messages))));

        $facts = [];
        foreach ($entries as $entry) {
            $step = $steps[$entry->step_id ?? ''] ?? null;
            if ($step !== null) {
                $result = $step->result ?? [];
                $messageId = $result['message_id'] ?? null;
                $message = is_string($messageId) ? $messages[$messageId] ?? null : null;
                $facts[$entry->id] = ['step' => self::present([
                    'kind' => $step->kind->value,
                    ...array_diff_key($result, self::HIDDEN),
                    'message' => $message === null ? null : self::message($message, $rooms[$message->room_id]['customer'] ?? null),
                ])];
            }
        }

        return $facts;
    }

    /**
     * Komu zpráva šla a co v ní stálo, se stejným zkrácením jako schválená odpověď ({@see ApprovedMessages::brief()}).
     *
     * @return array<string, mixed>
     */
    private static function message(RoomMessage $message, ?Person $customer): array
    {
        $brief = ApprovedMessages::brief($message);

        return self::present([
            'to' => $customer?->shownName(),
            'channel' => $brief['channel'],
            'text' => $brief['text'],
            'truncated' => $brief['truncated'] ? true : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function present(array $values): array
    {
        return array_filter($values, fn (mixed $value) => $value !== null);
    }
}
