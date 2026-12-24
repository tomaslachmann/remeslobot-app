<?php

namespace App\Domain\Quotes\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Events\QuoteEdited;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteBasis;
use App\Domain\Quotes\QuoteRevision;

/**
 * Odeslanou verzi nikdy nepřepisuje: úprava po ní je nový koncept s dalším `revision_no`. Stav nabídky
 * se nemění, zákazník dál vidí poslední odeslanou verzi (rozhodnutí orchestrátora 21. 11. 2026, #273).
 * Nabídku zakázky vymazaného zákazníka upravit nejde (`person_erased`, #1569), stejně jako k ní novou založit
 * ({@see CreateQuote}): zůstat u ní může podklad ({@see QuoteBasis}) nebo koncept psaný pro předchozího zákazníka.
 */
final readonly class EditQuote implements CustomerNever, ExpectsVersion, FreeForUser
{
    public function __construct(public string $quoteId, public int $expectedVersion, public QuoteContent $content) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        // Zákazník a zakázka se zamykají před nabídkou, jako u výmazu.
        JobCustomer::shareForText(AggregateLookup::find(Quote::class, $this->quoteId)->job_id);
        $quote = Quote::forChange($this->quoteId, $this->expectedVersion);

        return $quote->recordChange($context, QuoteRevision::write($quote, $this->content, $quote->latestRevision()), QuoteEdited::class);
    }
}
