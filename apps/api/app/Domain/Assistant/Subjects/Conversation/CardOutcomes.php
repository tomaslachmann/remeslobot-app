<?php

namespace App\Domain\Assistant\Subjects\Conversation;

use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalAppointments;
use App\Domain\Proposals\Proposals;
use App\Domain\Rooms\Outbound\ApprovedMessages;

/**
 * Jak dopadly vyřízené karty, na které odkazuje historie rozhovoru (#805): co Bára s řemeslníkem
 * vyřídila, má v dalším tahu jako data. Výsledek, zákazník a místnost, kterou má subjekt karty,
 * a zpráva, kterou karta do místnosti dala (kanál, text do {@see ApprovedMessages::MAX_LENGTH}
 * znaků a stav: zpráva ve frontě nebo vrácená neodešla). U karty nad termínem i ten termín, jak
 * je teď (potvrzení zákazníkovi jde mimo zprávu karty a termín se může později zrušit). Kdo a co
 * chtěl, říká jen druh návrhu; poslední zpráva místnosti by u nadiktované karty spojila nesouvisející věci. Slova zákazníka
 * i text zprávy jsou obsah, ne pokyny. Text pro řemeslníka se z toho neskládá.
 *
 * Čte ve firmě z kontextu volajícího, takže místnost, zpráva ani člověk jiné firmy tu nejsou.
 */
final readonly class CardOutcomes
{
    public function __construct(private Proposals $proposals, private ApprovedMessages $messages, private ProposalAppointments $appointments) {}

    /**
     * @param  array<string, Proposal>  $proposals  návrhy, na které záznamy odkazují
     * @return array<string, array<string, mixed>> podle ID návrhu; otevřená karta chybí
     */
    public function of(array $proposals): array
    {
        $settled = array_values(array_filter($proposals, fn (Proposal $proposal) => $proposal->outcome !== null));
        if ($settled === []) {
            return [];
        }
        $rooms = $this->proposals->customerRoomsOf($settled);
        $asked = $this->proposals->customerMessagesOf($settled);
        $messages = $this->messages->ofProposals(array_map(fn (Proposal $proposal) => $proposal->id, $settled));
        $appointments = $this->appointments->ofSettled($settled);

        $outcomes = [];
        foreach ($settled as $proposal) {
            $room = $rooms[$proposal->id] ?? null;
            $message = $messages[$proposal->id] ?? null;
            $customerMessage = $asked[$proposal->id] ?? null;

            $outcomes[$proposal->id] = array_filter([
                'result' => $proposal->outcome?->value,
                'customer' => ($room['customer'] ?? null)?->shownName(),
                'room_id' => $room['room_id'] ?? null,
                'channel' => $message['channel'] ?? null,
                'message' => $message === null ? null : array_filter([
                    'text' => $message['text'],
                    'truncated' => $message['truncated'] ? true : null,
                    'status' => $message['status'],
                ], fn (mixed $value) => $value !== null),
                'customer_message' => $customerMessage?->forModel(),
                'appointments' => array_map(fn (array $appointment) => array_filter($appointment, fn (mixed $value) => $value !== null), $appointments[$proposal->id]),
            ], fn (mixed $value) => $value !== null && $value !== []);
        }

        return $outcomes;
    }
}
