<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Rooms\CustomerMessages\CustomerMessages;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Stops\StopFacts;
use App\Domain\Rooms\RoomMessage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Co po schválení karty zákazníkovi odešlo (#805): odchozí zpráva, kterou řemeslník schválil návrhem
 * (`proposal_id`), jedním dotazem pro celý výtah ({@see self::brief()}). Text je zkrácený na {@see self::MAX_LENGTH} znaků,
 * celá zpráva je v historii místnosti. Stav říká, jestli opravdu odešla, nebo teprve čeká (okno na
 * vrácení, tiché hodiny). Čte ve firmě z `CompanyContext::run()` (RLS): zpráva jiné firmy tu není.
 */
final readonly class ApprovedMessages
{
    /** Kolik znaků odeslaného textu nese kontext rozhovoru s řemeslníkem (#802, rozbor Fable). */
    public const int MAX_LENGTH = 300;

    /**
     * Odchozí zpráva každého návrhu z `$proposalIds`, u víc pokusů do téže místnosti nejnovější. Návrh se zprávami víc
     * zákazníkům (přesun víc termínů jednou kartou, #1611) ve výsledku chybí: stav jedné by se četl jako stav všech.
     *
     * @param  list<string>  $proposalIds  malými písmeny, jak je vrací databáze
     * @return array<string, array{channel: string, text: string, truncated: bool, status: string|null, why_not_sent: string|null}> podle ID návrhu; návrh bez zprávy chybí
     */
    public function ofProposals(array $proposalIds): array
    {
        if ($proposalIds === []) {
            return [];
        }
        $messages = [];
        $rooms = [];
        $query = RoomMessage::query()->whereIn('proposal_id', $proposalIds)->where('direction', MessageDirection::Outbound->value)->orderBy('created_at')->orderBy('id');
        foreach ($query->get() as $message) {
            $messages[(string) $message->proposal_id] = [...self::brief($message), 'status' => $message->status?->value, 'why_not_sent' => StopFacts::why($message->status_reason)];
            $rooms[(string) $message->proposal_id][$message->room_id] = true;
        }

        return array_filter($messages, fn (string $id): bool => count($rooms[$id]) === 1, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Do kdy ještě čeká na okno zpráv (`held_until`, třeba „Ráno v …“, #465) odchozí zpráva návrhu `$proposalId`,
     * která neodešla ani se nevrátila; `null`, když nečeká.
     */
    public function heldUntil(string $proposalId): ?CarbonImmutable
    {
        return self::held(RoomMessage::query()->where('proposal_id', $proposalId));
    }

    /** Totéž pro odchozí zprávu `$messageId` (nový pokus po „Poslat znovu?“ s „Ráno v …“, #465). */
    public function messageHeldUntil(string $messageId): ?CarbonImmutable
    {
        return Str::isUuid($messageId) ? self::held(RoomMessage::query()->whereKey($messageId)) : null;
    }

    /** @param  Builder<RoomMessage>  $query */
    private static function held(Builder $query): ?CarbonImmutable
    {
        return $query->where('direction', MessageDirection::Outbound->value)->where('status', OutboundStatus::Queued)
            ->whereNotNull('held_until')->orderByDesc('id')->first(['held_until'])?->held_until;
    }

    /**
     * Odchozí zpráva, jak ji nese kontext rozhovoru s řemeslníkem: kanál a text zkrácený na
     * {@see self::MAX_LENGTH} znaků s příznakem zkrácení. Jediné místo toho pravidla pro schválenou
     * odpověď i zprávu, kterou Bára poslala sama (krok v rozhovoru, #291).
     *
     * @return array{channel: string, text: string, truncated: bool}
     */
    public static function brief(RoomMessage $message): array
    {
        $text = CustomerMessages::shortened($message->body, self::MAX_LENGTH);

        return ['channel' => $message->channel, 'text' => $text, 'truncated' => $text !== $message->body];
    }
}
