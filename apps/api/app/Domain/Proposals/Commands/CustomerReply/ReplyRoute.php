<?php

namespace App\Domain\Proposals\Commands\CustomerReply;

use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Actions\QueueMessage;
use App\Domain\Rooms\Outbound\ApprovedReply;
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
    public function __construct(private MessageRoutes $routes, private TurnOrigins $origins, private PersonContact $contact) {}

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
     * kanál nedoručuje, vstup zmizel) nebo ji zastaví nastavení zákazníka při zařazení ({@see QueueMessage::stop()}: zákaz
     * kontaktu, „nikdy nezahajuj“, „mluvím jen já“). Kontrolu obsahu dělá příkaz ({@see CustomerReplyCommand::route()}).
     *
     * @param  array<string, mixed>  $input  vstup uloženého návrhu
     */
    public function of(array $input, Proposal $proposal): ?MessageRoute
    {
        $claimed = InitiatedBy::tryFrom(is_string($input['initiated_by'] ?? null) ? $input['initiated_by'] : '');
        $replyTo = is_string($input['reply_to_input_id'] ?? null) ? $input['reply_to_input_id'] : null;
        if ($claimed === null) {
            return null;
        }
        $origin = $this->origin($proposal->turn_id, $claimed, $replyTo);
        $via = $this->via(['reply_to_input_id' => $replyTo, ...(is_string($input['channel'] ?? null) ? ['channel' => $input['channel']] : [])], $proposal->subject_id, $proposal->turn_id, $origin);
        // Odpověď z karty je psaná zpráva, i na vzkaz z hovoru ({@see ApprovedReply::partOfConversation()}).
        $route = $this->routes->choose($proposal->company_id, $proposal->subject_id, false, $replyTo, $via, $via !== null);

        if (! $route instanceof MessageRoute || ! is_array($input['reply'] ?? null)) {
            return null;
        }
        // Zařazení by ji zastavilo stejnou kontrolou ({@see QueueMessage::stop()}) se vstupy schválené odpovědi; kdo schválí, na ní nezávisí.
        $reply = new ApprovedReply($proposal->id, $input['reply'], '');
        $template = $reply->references()['template'] ?? null;

        return QueueMessage::stop($route->roomId, $origin, $reply->allowedWhenSilent(), $template, null) === null ? $route : null;
    }

    /** Původ, který doloží tah `$turnId` ({@see TurnOrigins::allowed()}); bez tahu `null`. Ve výpisu se tah ptá jednou ({@see ScopedMemo}). */
    private function allowed(?string $turnId): ?InitiatedBy
    {
        return $turnId === null ? null : ScopedMemo::remember(TurnOrigins::class.":{$turnId}", fn (): ?InitiatedBy => $this->origins->allowed($turnId));
    }
}
