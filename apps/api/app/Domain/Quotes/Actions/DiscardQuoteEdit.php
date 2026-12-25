<?php

namespace App\Domain\Quotes\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Quotes\Events\QuoteEditDiscarded;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\SentQuotes;

/**
 * Zahodí neodeslanou úpravu nabídky, která už odešla ({@see Quote::deleteUnsentRevision()}): zase platí poslední odeslaná
 * verze a zákazník ji může přijmout ({@see SentQuotes::withNewerVersion()}). Zákazník úpravu neviděl. Nabídku, která nikdy
 * neodešla, maže {@see DeleteQuoteDraft}. Výsledek nese odeslanou verzi, která zůstala.
 */
final readonly class DiscardQuoteEdit implements CustomerNever, ExpectsVersion, FreeForUser
{
    public const string NOTHING_TO_DISCARD = 'quote_edit_missing';

    public function __construct(public string $quoteId, public int $expectedVersion) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $quote = Quote::forChange($this->quoteId, $this->expectedVersion);
        $edit = $quote->latestRevision();
        $sent = SentQuotes::latest($quote->id);
        if ($sent === null || $edit->sent_at !== null) {
            throw new Rejection(self::NOTHING_TO_DISCARD, 'Nabídka nemá neodeslanou úpravu, kterou by šlo zahodit.');
        }
        $changed = $quote->recordChange($context, $edit, QuoteEditDiscarded::class);
        $quote->deleteUnsentRevision();

        return [...$changed, 'revision_id' => $sent->id, 'revision_no' => $sent->revision_no];
    }
}
