<?php

namespace App\Domain\Proposals\Commands\CustomerReply;

use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\OutboundContent;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\Outbound\Route\MessageRoute;
use App\Domain\Rooms\Outbound\Route\MessageRoutes;
use App\Support\Memo\ScopedMemo;

/**
 * Původ a kanál odpovědi z karty `customer_reply`: jediné místo, které je skládá z obsahu návrhu, pro odeslání
 * ({@see CustomerReplyCommand::execute()}) i pro kartu, která ukazuje, kudy odpověď půjde teď (#788, {@see self::of()}).
 */
final readonly class ReplyRoute
{
    public function __construct(private MessageRoutes $routes, private TurnOrigins $origins, private MessageOrigins $messageOrigins, private PersonContact $contact) {}

    /** Tvrzený původ, pokud ho dovolí tah `$turnId`; jinak `assistant` (nejpřísnější hranice). */
    public function origin(?string $turnId, InitiatedBy $claimed, ?string $replyTo): InitiatedBy
    {
        $allowed = $this->allowed($turnId);

        return $claimed === $allowed && ($claimed !== InitiatedBy::Reply || $replyTo !== null) ? $claimed : InitiatedBy::Assistant;
    }

    /**
     * Kanál, kterým odpověď jde: kanál na přání (#1593), jinak u první zprávy člověku, který ještě nenapsal, kanál jeho
     * zapsaného kontaktu (#1926) a jen když její původ doložil tah karty; jinak `null` a platí výchozí pravidlo kanálu.
     *
     * @param  array{reply_to_input_id: string|null, channel?: string}  $input  vstup příkazu
     */
    public function via(array $input, string $roomId, ?string $turnId, InitiatedBy $origin): ?string
    {
        $first = $origin === $this->allowed($turnId) && $input['reply_to_input_id'] === null && ! isset($input['channel'])
            ? $this->contact->firstChannel($roomId) : null;

        return $input['channel'] ?? $first;
    }

    /**
     * Kudy by odpověď odešla, kdyby ji řemeslník schválil teď: odeslání rozhoduje stejnou cestou
     * ({@see CustomerOutbox::send()}), jen se nic nezařadí. `null`, když by neodešla: hranice ji odmítne (bez kontaktu,
     * kanál nedoručuje, vstup zmizel) nebo ji zastaví nastavení zákazníka při zařazení ({@see CustomerStop::queued()}: zákaz
     * kontaktu, „nikdy nezahajuj“, „mluvím jen já“). Kontrolu obsahu dělá příkaz ({@see CustomerReplyCommand::route()}).
     *
     * @param  array<string, mixed>  $input  vstup uloženého návrhu
     * @param  OutboundContent  $content  zpráva, jak by ji schválení předalo odchozím zprávám
     */
    public function of(array $input, Proposal $proposal, OutboundContent $content): ?MessageRoute
    {
        $claimed = InitiatedBy::tryFrom(is_string($input['initiated_by'] ?? null) ? $input['initiated_by'] : '');
        $replyTo = is_string($input['reply_to_input_id'] ?? null) ? $input['reply_to_input_id'] : null;
        if ($claimed === null) {
            return null;
        }
        $origin = $this->origin($proposal->turn_id, $claimed, $replyTo);
        $via = $this->via(['reply_to_input_id' => $replyTo, ...(is_string($input['channel'] ?? null) ? ['channel' => $input['channel']] : [])], $proposal->subject_id, $proposal->turn_id, $origin);
        $route = $this->routes->choose($proposal->company_id, $proposal->subject_id, $content->partOfConversation(), $replyTo, $via, $via !== null);

        if (! $route instanceof MessageRoute) {
            return null;
        }
        // Zařazení by ji zastavilo stejnou kontrolou ({@see CustomerStop::queued()}) se vstupy obsahu `$content`, jak je předá
        // fronta, i s původem pravidel ({@see CustomerStop::rulesOrigin()}, #2064).
        $references = $content->references();
        $rules = CustomerStop::rulesOrigin($this->messageOrigins->of($origin), $content->heldAsAssistant());
        $stop = CustomerStop::queued($route->roomId, $rules, $content->allowedWhenSilent(), $references['template'] ?? null, $references['topic'] ?? null);

        return $stop === null ? $route : null;
    }

    /** Původ, který doloží tah `$turnId` ({@see TurnOrigins::allowed()}); bez tahu `null`. Ve výpisu se tah ptá jednou ({@see ScopedMemo}). */
    private function allowed(?string $turnId): ?InitiatedBy
    {
        return $turnId === null ? null : ScopedMemo::remember(TurnOrigins::class.":{$turnId}", fn (): ?InitiatedBy => $this->origins->allowed($turnId));
    }
}
