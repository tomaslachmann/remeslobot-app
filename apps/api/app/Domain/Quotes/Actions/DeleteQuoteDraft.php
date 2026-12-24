<?php

namespace App\Domain\Quotes\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Quotes\Events\QuoteDraftDeleted;
use App\Domain\Quotes\Quote;

/**
 * Smaže nabídku, která nikdy neodešla (stav `draft`), i s jejím konceptem a položkami (jako `DeleteDocumentDraft`).
 * Zákazník ji neviděl, takže smazání nic neruší. Nabídku, která už odešla, touhle akcí smazat nejde
 * (ADR 0006), místo smazání ji jde stáhnout ({@see WithdrawQuote}); smaže ji jen výmaz zákazníka (#1569). Rozpracovaný koncept nad odeslanou
 * verzí tahle akce nemaže.
 */
final readonly class DeleteQuoteDraft implements CustomerNever, ExpectsVersion, FreeForUser
{
    public const string NOT_DRAFT = 'quote_not_draft';

    public function __construct(public string $quoteId, public int $expectedVersion) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $quote = LockedAggregate::find(Quote::class, $this->quoteId);
        AggregateVersion::expect($quote, $this->expectedVersion);
        if ($quote->state !== Quote::DRAFT) {
            throw new Rejection(self::NOT_DRAFT, 'Odeslanou nabídku nejde smazat, jde ji jen stáhnout.');
        }
        $result = $quote->recorded($context, $quote->latestRevision(), QuoteDraftDeleted::class);
        $quote->deleteWithRevisions();

        return $result;
    }
}
