<?php

namespace App\Domain\Proposals\Commands\SendQuote\Returned;

use App\Domain\Actions\Actor;
use App\Domain\Proposals\Commands\ResendMessage\Returned\ReturnedMessageQuestion;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Quotes\SentQuotes;
use App\Domain\Rooms\Outbound\Returned\ReturnedMatter;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Database\Eloquent\Builder;

/**
 * Nabídka, jejíž úpravu řemeslník zahodil: zase platí poslední odeslaná verze ({@see SentQuotes::latest()}), ale zpráva
 * s ní kvůli úpravě neodešla. Bára se zeptá, jestli ji poslat (zakladatel 25. 12. 2026: „Nabídnout poslat původní
 * (Doporučeno)“). Podpis otázka nechce: tuhle verzi už řemeslník podepsal.
 */
final readonly class ReturnedQuote implements ReturnedMatter
{
    public const string NAME = 'quote';

    /** Zpráva „Posílám nabídku“; doplní částku, zákazníka a platnost, jak je říkají karty nabídky. */
    public const string QUOTE = 'Původní nabídku na %s (%s)%s zákazník nedostal. Mám mu ji poslat?';

    /** Odpověď s cenou; doplní zákazníka a znění zprávy. */
    public const string REPLY = 'Původní nabídka zase platí, ale zákazník (%2$s) nedostal zprávu s její cenou: „%4$s“ Mám mu ji poslat?';

    /** Fakt pro Báru, dokud otázka čeká. TODO(#746): text pro model bez evalu. */
    public const string NOTE = ' Zpráva s původní cenou, která mu neodešla, je připravená a čeká na slovo řemeslníka: má mu odejít?';

    public function __construct(private ReturnedMessageQuestion $question) {}

    public function name(): string
    {
        return self::NAME;
    }

    /** „Posílám nabídku“ poslední odeslané verze má přednost před odpovědí, která říká cenu nabídky (tvrzení s `quote_id`). */
    public function messages(Builder $stopped, string $matterId): Builder
    {
        $key = self::sentKey($matterId);

        return $stopped->where(fn (Builder $about) => $about->where('idempotency_key', $key)->orWhereJsonContains('claims', [['quote_id' => $matterId]]))
            ->orderByRaw('(idempotency_key is not distinct from ?) desc', [$key]);
    }

    public function settle(RoomMessage $message, string $matterId, Actor $actor, string $key, ?string $followsId): void
    {
        $sent = SentQuotes::latest($matterId);
        $about = $sent === null ? null : SendQuoteCommand::about($sent);
        if ($about !== null) {
            $text = $message->idempotency_key === self::sentKey($matterId) ? self::QUOTE : self::REPLY;
            $this->question->ask($message, sprintf($text, ...[...$about, $message->body]), $actor, $key, $followsId);
        }
    }

    public function note(RoomMessage $message): string
    {
        return $this->question->waits($message) ? self::NOTE : '';
    }

    /** Klíč zprávy „Posílám nabídku“ s poslední odeslanou verzí; nabídka bez odeslané verze žádnou takovou zprávu nemá. */
    private static function sentKey(string $quoteId): string
    {
        return QuoteSentMessage::key((string) SentQuotes::latest($quoteId)?->id);
    }
}
