<?php

namespace App\Http\Resources\Proposals;

use App\Domain\People\Person;
use App\Domain\Proposals\OpenProposal;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Outbound\ReachableChannels;
use App\Domain\Rooms\RoomMessage;

/**
 * Adresa, na kterou odejde zpráva, kterou karta drží (karta stropu zpráv: `payload.withdrawal.message_id`, #788).
 * Skládá se při každém čtení výpisu, ne při vzniku karty: karta čeká i do dalšího dne a kontakt člověka se mezitím
 * může změnit, takže řemeslník vždy vidí adresu, kterou by odeslání vybralo teď (stejná cesta,
 * {@see ReachableChannels::addressIn()}, příjemce podle {@see Addressee}). Nic se neukládá, žádná kopie osobního údaje.
 * Adresa chybí tam, kam zpráva nepůjde (kanál bez adresy, člověk bez kontaktu, vlastní číslo).
 */
final readonly class WithdrawnMessageRecipients
{
    public function __construct(private ReachableChannels $reachable) {}

    /**
     * @param  list<OpenProposal>  $proposals
     * @return array<string, MessageRecipient> podle ID návrhu; chybí u karet bez adresy
     */
    public function of(array $proposals): array
    {
        $held = [];
        foreach ($proposals as $open) {
            $withdrawal = $open->proposal->payload['withdrawal'] ?? null;
            $messageId = is_array($withdrawal) ? ($withdrawal['message_id'] ?? null) : null;
            if (is_string($messageId)) {
                $held[$open->proposal->id] = [$open, $messageId];
            }
        }
        if ($held === []) {
            return [];
        }
        $messages = RoomMessage::query()->whereIn('id', array_values(array_unique(array_column($held, 1))))->get()->keyBy('id');
        $addressed = [];
        foreach ($held as $proposalId => [$open, $messageId]) {
            $message = $messages->get($messageId);
            $recipient = $message === null ? null : Addressee::recipient($message->company_id, $message->room_id, $message->reply_to_id);
            $address = $recipient === null ? null : $this->reachable->addressIn($message->channel, $recipient);
            if ($address !== null) {
                $addressed[$proposalId] = [$address, $recipient->personId, $open->customer?->id];
            }
        }
        $others = array_values(array_unique(array_filter(array_map(fn (array $a) => $a[1] !== null && $a[1] !== $a[2] ? $a[1] : null, $addressed))));
        $names = [];
        foreach ($others === [] ? [] : Person::query()->with('identifiers')->whereIn('id', $others)->get() as $person) {
            $names[$person->id] = $person->shownName();
        }

        return array_map(fn (array $a) => new MessageRecipient($a[0], $a[1] !== null && $a[1] !== $a[2] ? ($names[$a[1]] ?? null) : null), $addressed);
    }
}
