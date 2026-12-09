<?php

namespace App\Domain\Rooms\Channels\Storefront;

use App\Domain\Events\EventLog;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\Rooms\Channels\Storefront\Authors\StorefrontAuthors;
use App\Domain\Rooms\Channels\Storefront\QuickReplies\OfferedTimeReplies;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\Outbound\Links\MessageLinks;
use App\Domain\Rooms\Outbound\Links\UnavailableLink;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;

final readonly class StorefrontReplies
{
    /** Tolik zpráv se pošle najednou; gateway při plné stránce čte hned dál (`PAGE_SIZE` tam). */
    private const int PAGE_SIZE = 50;

    public function __construct(private StorefrontMessages $messages, private EventLog $log, private StorefrontAuthors $authors, private MessageLinks $links, private OfferedTimeReplies $offers) {}

    /**
     * Jen potvrzeně odeslané zprávy navázané na vstup téže relace výlohy. Přesměrování místnosti
     * nepřebíráme. Kurzor je pozice logu, aby později odeslaná starší zpráva nebyla přeskočena.
     *
     * Relace výlohy sloučeného člověka (#1112) jde přes sloučení na výsledného (#1113): jeho místnost a jeho vstupy.
     * Sloučení přesunulo zprávy sloučeného do místnosti výsledného a autora přepsalo na výsledného.
     *
     * @return array{room_id: string|null, messages: list<array{id: string, text: string, cursor: string, author: array{kind: 'assistant'|'tradesman', name: string}, quick_replies?: list<string>}>}
     */
    public function since(string $companyId, string $session, string $after): array
    {
        $personId = $this->messages->personId($companyId, $session);
        if ($personId === null) {
            return ['room_id' => null, 'messages' => []];
        }

        return CompanyContext::run($companyId, function () use ($personId, $after): array {
            $personId = PersonMerge::currentId($personId);
            $roomId = RoomCustomer::roomIdOfPerson($personId);

            return [
                'room_id' => $roomId,
                'messages' => $roomId === null ? [] : $this->replies($roomId, $personId, $after),
            ];
        });
    }

    /** @return list<array{id: string, text: string, cursor: string, author: array{kind: 'assistant'|'tradesman', name: string}, quick_replies?: list<string>}> */
    private function replies(string $roomId, string $personId, string $after): array
    {
        /** @var array<string, RoomMessage> $replies */
        $replies = [];
        // Bez vlastní odpovědi v místnosti se do logu vůbec nejde: to je obvyklé dotazování.
        $sent = $this->log->settledAfter(MessageStatusChanged::class, function () use (&$replies, $roomId, $personId): array {
            $replies = self::query($roomId, $personId)->get()->keyBy('id')->all();

            return array_keys($replies);
        }, ['status' => OutboundStatus::Sent->value], $after, self::PAGE_SIZE);

        $offers = $this->offers->for($roomId, array_intersect_key($replies, array_flip(array_column($sent, 'aggregate_id'))));
        $messages = [];
        foreach ($sent as $event) {
            $message = $replies[$event['aggregate_id']];
            try {
                // Zákazník relace dostane adresu odkazu; uložený text nese zástupné místo (#277).
                $text = $this->links->expand($message);
            } catch (UnavailableLink $e) {
                // Mrtvý nebo cizí odkaz výloha neukáže: vynechá jen tuhle zprávu (#277).
                report($e);

                continue;
            }
            $author = $this->authors->of($message->author_kind);
            $messages[] = [
                'id' => $event['aggregate_id'],
                'text' => $text,
                'cursor' => $event['position'],
                // Odchozí zprávu výlohy píše jen parťák, nebo řemeslník sám: to jsou moduly registru.
                'author' => ['kind' => $author->name(), 'name' => $author->displayName($message)],
                // Časy z nabídky jako tlačítka jen u poslední zprávy, po které zákazník nepsal (#1815).
                ...(isset($offers[$message->id]) ? ['quick_replies' => $offers[$message->id]] : []),
            ];
        }

        return $messages;
    }

    /**
     * Odpovědi na vstupy relace v místnosti `$roomId`, i když do ní přišly přesunem: místnost člověka přesouvá jen
     * sloučení lidí (#1112) a jeho vstupy z výlohy mají po sloučení autora výsledného (#1113). Přesun z místnosti bez
     * člověka (přiřazení) relace nepřebírá: vstup z výlohy má vždy autora, vstup místnosti bez člověka nikdy.
     *
     * @return EloquentBuilder<RoomMessage>
     */
    private static function query(string $roomId, string $personId): EloquentBuilder
    {
        return RoomMessage::query()
            ->where('room_id', $roomId)->where('channel', 'storefront')
            ->whereIn('status', OutboundStatus::reached())
            ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('room_messages as input')
                ->whereColumn('input.id', 'room_messages.reply_to_id')->where('input.room_id', $roomId)
                ->where('input.author_person_id', $personId)->where('input.direction', MessageDirection::Inbound->value)
                ->where('input.channel', 'storefront')->where('input.provider', 'storefront'));
    }
}
