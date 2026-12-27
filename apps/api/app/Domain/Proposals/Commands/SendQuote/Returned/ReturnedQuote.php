<?php

namespace App\Domain\Proposals\Commands\SendQuote\Returned;

use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Commands\ResendMessage\Returned\ReturnedMessageQuestion;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ReturnedQuoteQuestions;
use App\Domain\Quotes\Events\QuoteEditDiscarded;
use App\Domain\Quotes\Messages\Sent\QuoteSentTemplate;
use App\Domain\Quotes\SentQuotes;
use App\Domain\Rooms\Outbound\Returned\ReturnedChange;
use App\Domain\Rooms\Outbound\Returned\ReturnedMatter;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Database\Eloquent\Builder;

/**
 * Nabídka, jejíž úpravu řemeslník zahodil ({@see QuoteEditDiscarded}): zase platí poslední odeslaná verze
 * ({@see SentQuotes::latest()}), ale zpráva s ní kvůli úpravě neodešla. Bára se zeptá, jestli ji poslat (zakladatel
 * 25. 12. 2026: „Nabídnout poslat původní (Doporučeno)“). Podpis otázka nechce: tuhle verzi už řemeslník podepsal.
 *
 * Cena, která se vrátí jinak než zahozením úpravy (nová verze se stejnou cenou), sem nepatří: nová verze je nová zpráva.
 *
 * Dokud otázka čeká, Bára tutéž nabídku nepřipomene ({@see ReturnedQuoteQuestions}, #2522).
 */
final readonly class ReturnedQuote implements ReturnedMatter, ReturnedQuoteQuestions
{
    public const string NAME = 'quote';

    /** Zpráva „Posílám nabídku“; doplní částku, zákazníka a platnost, jak je říkají karty nabídky. */
    public const string QUOTE = 'Původní nabídku na %s (%s)%s zákazník nedostal. Mám mu ji poslat?';

    /** Odpověď s cenou; doplní zákazníka a znění zprávy. */
    public const string REPLY = 'Původní nabídka zase platí, ale zákazník (%2$s) nedostal zprávu s její cenou: „%4$s“ Mám mu ji poslat?';

    /** Fakt pro Báru, dokud otázka čeká. TODO(#746): text pro model bez evalu. */
    public const string NOTE = 'Zpráva s původní cenou, která mu neodešla, je připravená a čeká na slovo řemeslníka: má mu odejít?';

    public function __construct(private ReturnedMessageQuestion $question) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function returnedBy(StoredEvent $event): ?string
    {
        return $event->is(QuoteEditDiscarded::class) ? $event->aggregateId : null;
    }

    /**
     * „Posílám nabídku“ poslední odeslané verze má přednost před odpovědí, kterou řemeslník schválil na kartě a která
     * říká cenu nabídky (tvrzení s `quote_id`). Připomenutí nabídky z myšlení (#56) tvrzení nese taky, ale zahajuje ho
     * Bára sama a řemeslník ho neschvaloval, proto sem nepatří: je to šablona.
     */
    public function messages(Builder $stopped, string $matterId): Builder
    {
        $key = self::sentKey($matterId);

        return self::about($stopped, $matterId, $key)->orderByRaw('(idempotency_key is not distinct from ?) desc', [$key]);
    }

    /** Odpověď s cenou na dotaz odpovídá; „Posílám nabídku“ ({@see QuoteSentTemplate}) ne. */
    public function answers(RoomMessage $message): bool
    {
        return $message->template !== QuoteSentTemplate::NAME;
    }

    public function settle(RoomMessage $message, ReturnedChange $change): void
    {
        $sent = SentQuotes::latest($change->matterId);
        $about = $sent === null ? null : SendQuoteCommand::about($sent);
        if ($about !== null) {
            $text = $message->idempotency_key === self::sentKey($change->matterId) ? self::QUOTE : self::REPLY;
            $this->question->ask($message, sprintf($text, ...[...$about, $message->body]), $change);
        }
    }

    public function note(RoomMessage $message): string
    {
        return $this->question->waits($message) ? self::NOTE : '';
    }

    public function waitingOn(string $quoteId): ?Proposal
    {
        return $this->question->waitingAmong(self::about(RoomMessage::query(), $quoteId, self::sentKey($quoteId)));
    }

    /**
     * Ze zpráv `$messages` „Posílám nabídku“ pod klíčem `$sentKey` a schválené odpovědi s cenou nabídky `$quoteId`
     * ({@see self::messages()}).
     *
     * @param  Builder<RoomMessage>  $messages
     * @return Builder<RoomMessage>
     */
    private static function about(Builder $messages, string $quoteId, string $sentKey): Builder
    {
        return $messages->where(fn (Builder $about) => $about->where('idempotency_key', $sentKey)
            ->orWhere(fn (Builder $reply) => $reply->whereNull('template')->whereNotNull('proposal_id')->whereJsonContains('claims', [['quote_id' => $quoteId]])));
    }

    /** Klíč zprávy „Posílám nabídku“ s poslední odeslanou verzí; nabídka bez odeslané verze žádnou takovou zprávu nemá. */
    private static function sentKey(string $quoteId): string
    {
        return QuoteSentMessage::key((string) SentQuotes::latest($quoteId)?->id);
    }
}
