<?php

namespace App\Http\Resources\Proposals;

use App\Domain\People\Person;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\RoutesMessage;
use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Types\Approval\ApprovalCall;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Outbound\ReachableChannels;
use App\Domain\Rooms\Outbound\Route\MessageRoute;
use App\Domain\Rooms\RoomMessage;

/**
 * Kudy a kam odejde zpráva, o které karta rozhoduje (#788): kanál, adresa a příjemce. Karta ho ukáže podle dnešního
 * stavu: karta stropu zpráv zprávu, kterou drží (`payload.withdrawal.message_id`), karta schválení zprávy zákazníkovi
 * zprávu, kterou by schválení poslalo ({@see RoutesMessage}). Skládá se při každém čtení výpisu, ne při vzniku karty:
 * karta čeká a kontakt člověka se mezitím může změnit, takže řemeslník vidí to, co by odeslání vybralo teď (stejná cesta,
 * {@see ReachableChannels}), a při schválení se spočítá znovu. Nic se neukládá, žádná kopie osobního údaje. Kanál
 * chybí tam, kam zpráva nepůjde (žádný kontakt, vlastní číslo, ovladač nedoručuje, schválení by ji odmítlo); adresa tam, kde ji kanál nemá.
 */
final readonly class MessageRecipients
{
    public function __construct(private ReachableChannels $reachable, private Channels $channels, private DeferredCommands $commands) {}

    /**
     * @param  list<OpenProposal>  $proposals
     * @return array<string, MessageRecipient> podle ID návrhu; chybí u karet bez zprávy, která teď půjde
     */
    public function of(array $proposals): array
    {
        $routes = [...$this->withdrawn($proposals), ...$this->approved($proposals)];
        $resolved = [];
        foreach ($routes as $proposalId => [$route, $customerId]) {
            $channel = $this->channels->find($route->channel);
            $recipient = $route->recipient();
            $reached = $channel === null ? null : $this->reachable->addressIn($channel, $recipient);
            if ($reached !== null) {
                $resolved[$proposalId] = [$route->channel, $reached['address'], $recipient->personId, $customerId];
            }
        }
        $others = array_values(array_unique(array_filter(array_map(fn (array $r) => $r[2] !== null && $r[2] !== $r[3] ? $r[2] : null, $resolved))));
        $names = [];
        foreach ($others === [] ? [] : Person::query()->with('identifiers')->whereIn('id', $others)->get() as $person) {
            $names[$person->id] = $person->shownName();
        }

        return array_map(fn (array $r) => new MessageRecipient($r[0], $r[1], $r[2] !== null && $r[2] !== $r[3] ? ($names[$r[2]] ?? null) : null), $resolved);
    }

    /**
     * Karty stropu zpráv: zpráva, kterou karta drží, jde kanálem, kterým ji zařadil.
     *
     * @param  list<OpenProposal>  $proposals
     * @return array<string, array{MessageRoute, string|null}> trasa a ID zákazníka karty podle ID návrhu
     */
    private function withdrawn(array $proposals): array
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
        $routes = [];
        foreach ($held as $proposalId => [$open, $messageId]) {
            $message = $messages->get($messageId);
            if ($message !== null) {
                $routes[$proposalId] = [new MessageRoute($message->company_id, $message->room_id, $message->channel, $message->reply_to_id), $open->customer?->id];
            }
        }

        return $routes;
    }

    /**
     * Karty schválení se zprávou zákazníkovi: příkaz sám řekne, kudy by zpráva odešla teď.
     *
     * @param  list<OpenProposal>  $proposals
     * @return array<string, array{MessageRoute, string|null}> trasa a ID zákazníka karty podle ID návrhu
     */
    private function approved(array $proposals): array
    {
        $routes = [];
        foreach ($proposals as $open) {
            $stored = $open->proposal->type === ApprovalType::NAME ? ApprovalCall::stored($open->proposal->payload, $this->commands) : null;
            $route = $stored !== null && $stored[0] instanceof RoutesMessage ? $stored[0]->route($stored[1]->input, $open->proposal) : null;
            if ($route !== null) {
                $routes[$open->proposal->id] = [$route, $open->customer?->id];
            }
        }

        return $routes;
    }
}
