<?php

namespace App\Domain\Quotes\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Events\QuoteEdited;
use App\Domain\Quotes\Internal\RevisionRecords;
use App\Domain\Quotes\Quote;

/** Odeslaný obsah nikdy nepřepisuje: další koncept má nové revision_no. */
final readonly class EditQuote implements CustomerNever, ExpectsVersion, FreeForUser
{
    public function __construct(public string $quoteId, public int $expectedVersion, public QuoteContent $content) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $quote = Quote::forChange($this->quoteId, $this->expectedVersion);
        $revision = RevisionRecords::write($quote, $this->content, $quote->latestRevision());
        $quote->state = 'draft';

        return RevisionRecords::recorded($context, $quote, $revision, QuoteEdited::class);
    }
}
