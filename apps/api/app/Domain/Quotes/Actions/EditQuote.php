<?php

namespace App\Domain\Quotes\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Events\QuoteEdited;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;

/**
 * Odeslanou verzi nikdy nepřepisuje: úprava po ní je nový koncept s dalším `revision_no`. Stav nabídky
 * se nemění, zákazník dál vidí poslední odeslanou verzi (rozhodnutí orchestrátora 21. 11. 2026, #273).
 */
final readonly class EditQuote implements CustomerNever, ExpectsVersion, FreeForUser
{
    public function __construct(public string $quoteId, public int $expectedVersion, public QuoteContent $content) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $quote = Quote::forChange($this->quoteId, $this->expectedVersion);

        return $quote->recordChange($context, QuoteRevision::write($quote, $this->content, $quote->latestRevision()), QuoteEdited::class);
    }
}
