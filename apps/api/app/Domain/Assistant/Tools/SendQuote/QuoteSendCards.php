<?php

namespace App\Domain\Assistant\Tools\SendQuote;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\QuoteCards\QuoteCards;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Quotes\Quote;

/**
 * Karty „Poslat nabídku?“ (`send_quote`, #1531) na subjektu tahu: založení nad poslední verzí nabídky s kanálem, kterým
 * po souhlasu odejde odkaz zákazníkovi ({@see QuoteSentMessage::input()}, #1530); kostra karty nabídky je společná se
 * stažením ({@see QuoteCards}). Karty, které nová verze konceptu předběhla, stáhne `draft_quote`
 * ({@see self::STALE_WITHDRAWN}). Karta, kterou by odeslání odmítlo, nevznikne a Bára dostane důvod a co s ním
 * ({@see self::HINTS}).
 */
final readonly class QuoteSendCards
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NOT_PROPOSED = 'Karta k odeslání nabídky nevznikla: ';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_QUOTE = 'nabídku s tímhle quote_id ve firmě nenajdu. Pošli quote_id z výsledku draft_quote.';

    /**
     * Co Bára s důvodem udělá, podle kódu odmítnutí karty; kód bez věty nic nepřidá, důvod sám dostane vždy.
     * TODO(#746): změna textu pro model bez evalu.
     */
    public const array HINTS = [
        'quote_incomplete' => ' Zeptej se řemeslníka na sazbu DPH u položek s odhadem a pošli draft_quote znovu s quote_id, všemi položkami a u těchto s vat_code; pak zavolej send_quote znovu.',
        'quote_validity_lapsed' => ' Zeptej se řemeslníka, na jak dlouho má nabídka platit, a pošli draft_quote znovu s quote_id, všemi položkami a valid_days; pak zavolej send_quote znovu.',
        'quote_closed' => ' Řekni to řemeslníkovi a nabídni mu novou nabídku téže zakázky (draft_quote s job_id, bez quote_id).',
    ];

    /** Stažená karta předběhnutá novou verzí. TODO(#746): změna textu pro model bez evalu. */
    public const string STALE_WITHDRAWN = ' Kartu k odeslání předchozí verze téhle nabídky jsem stáhla; když ji má řemeslník poslat, zavolej send_quote znovu.';

    private const string FAILED = 'Karta k odeslání nabídky nešla založit';

    public function __construct(private QuoteCards $cards, private SendQuoteCommand $command, private QuoteSentMessage $message) {}

    /** Karta odeslání nabídky `$quoteId` v její dnešní verzi s textem karty pro model, nebo proč nevznikla. */
    public function raise(ToolCall $call, ToolRun $run, string $quoteId): ToolOutcome
    {
        return $this->cards->raise($call, $run, $quoteId, $this->command, self::NOT_PROPOSED, self::NO_QUOTE, self::HINTS, self::FAILED, fn (Quote $quote): array => $this->message->input($quote));
    }
}
