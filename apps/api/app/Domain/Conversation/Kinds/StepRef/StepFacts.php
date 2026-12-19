<?php

namespace App\Domain\Conversation\Kinds\StepRef;

use App\Domain\Conversation\ConversationEntry;
use App\Domain\Documents\Totals\SpokenAmount;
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
        $steps = $this->ofSteps($stepIds === [] ? [] : AssistantStep::query()->whereKey($stepIds)->get()->all());

        $facts = [];
        foreach ($entries as $entry) {
            $step = $steps[$entry->step_id ?? ''] ?? null;
            if ($step !== null) {
                $facts[$entry->id] = ['step' => $step];
            }
        }

        return $facts;
    }

    /**
     * Kroky `$steps` jako data pro model, stejně jako v historii (#1717: i výčet kroků tahu ve výtce vrácené odpovědi).
     *
     * @param  array<int, AssistantStep>  $steps
     * @return array<string, array<string, mixed>> podle ID kroku, v pořadí `$steps`
     */
    public function ofSteps(array $steps): array
    {
        $messageIds = array_values(array_filter(array_map(fn (AssistantStep $step) => $step->result['message_id'] ?? null, $steps), is_string(...)));
        $messages = $messageIds === [] ? [] : RoomMessage::query()->whereKey($messageIds)->get()->keyBy('id')->all();
        $rooms = RoomCustomer::ofRooms(array_values(array_unique(array_map(fn (RoomMessage $message) => $message->room_id, $messages))));

        $facts = [];
        foreach ($steps as $step) {
            $result = $step->result ?? [];
            $messageId = $result['message_id'] ?? null;
            $message = is_string($messageId) ? $messages[$messageId] ?? null : null;
            $facts[$step->id] = self::present([
                'kind' => $step->kind->value,
                ...array_diff_key($result, self::HIDDEN),
                'message' => $message === null ? null : self::message($message, $rooms[$message->room_id]['customer'] ?? null),
            ]);
        }

        return $facts;
    }

    /**
     * Krok `$fact` ({@see ofSteps()}) s částkou k vyslovení ({@see SpokenAmount}) místo haléřů. Peníze nese jen krok
     * nákladu (`total` v haléřích s `currency`, `CostStep`); výsledek nástroje mu říká stejně. Holé haléře model
     * čte jako koruny (#2059). Pro výčet kroků tahu ve výtce vrácené odpovědi (#1717).
     *
     * TODO(#1717): historie kroky dál dostává v haléřích (od #1546); převést i ji je změna mimo tento PR.
     *
     * @param  array<string, mixed>  $fact
     * @return array<string, mixed>
     */
    public static function spoken(array $fact): array
    {
        $total = $fact['total'] ?? null;
        $currency = $fact['currency'] ?? null;
        if (! is_int($total)) {
            return $fact;
        }
        unset($fact['currency']);

        return [...$fact, 'total' => SpokenAmount::inCurrency($total, is_string($currency) ? $currency : null)];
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
