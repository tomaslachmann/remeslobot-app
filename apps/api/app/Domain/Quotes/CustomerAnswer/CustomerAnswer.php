<?php

namespace App\Domain\Quotes\CustomerAnswer;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\ConflictException;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Jobs\Job;
use App\Domain\Quotes\Actions\AcceptQuote;
use App\Domain\Quotes\Actions\DeclineQuote;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Společná brána odpovědi zákazníka na nabídku: přijetí ({@see AcceptQuote}) i odmítnutí
 * ({@see DeclineQuote}) se vážou na verzi, kterou zákazník viděl (ADR 0006), a jdou jen
 * u nabídky, která na zákazníka čeká a neprošla. Odpovídá jen zákazník nebo kontaktní osoba zakázky přes svůj odkaz.
 */
final class CustomerAnswer
{
    /** Odpovídá jen zákazník přes odkaz. Hodnota zůstává z doby, kdy šlo jen o přijetí (klíč textu v portálu). */
    public const string CUSTOMER_ONLY = 'quote_acceptance_customer_only';

    /** Nabídka na odpověď nečeká (koncept, přijatá, odmítnutá, prošlá i po uplynutí `valid_until`). */
    public const string NOT_AWAITING = 'quote_not_awaiting_acceptance';

    /** Řemeslník nabídku stáhl (#1541): neplatí, zákazník ji nepřijme ani neodmítne. */
    public const string WITHDRAWN = 'quote_withdrawn';

    /**
     * Zamkne nabídku a vrátí ji s poslední odeslanou verzi, na kterou zákazník odpovídá.
     *
     * @return array{Quote, QuoteRevision}
     *
     * @throws Rejection
     */
    public static function open(ActionContext $context, string $quoteId, string $revisionId, ?int $expectedVersion): array
    {
        $actor = $context->actor;
        if ($actor->kind !== ActorKind::CustomerLink || $actor->id === null) {
            throw new Rejection(self::CUSTOMER_ONLY, 'Na nabídku odpovídá jen zákazník přes svůj odkaz.');
        }
        $quote = LockedAggregate::find(Quote::class, $quoteId);
        if ($expectedVersion !== null) {
            AggregateVersion::expect($quote, $expectedVersion);
        }
        if (! Job::query()->findOrFail($quote->job_id)->involves($actor->id)) {
            throw (new ModelNotFoundException)->setModel(Quote::class, [$quote->id]);
        }
        $seen = SentQuotes::latest($quote->id);
        if ($seen === null) {
            throw new Rejection(self::NOT_AWAITING, 'Nabídka ještě neodešla.');
        }
        if (strtolower($seen->id) !== strtolower($revisionId)) {
            // Zákazník viděl jinou než poslední odeslanou verzi: odpověď by se vázala na cenu, kterou neviděl.
            throw new ConflictException("Nabídka {$quote->id} má novější odeslanou verzi než {$revisionId}.");
        }
        if ($quote->state === Quote::WITHDRAWN) {
            throw new Rejection(self::WITHDRAWN, 'Řemeslník nabídku stáhl, už neplatí.');
        }
        if ($quote->state !== Quote::SENT) {
            throw new Rejection(self::NOT_AWAITING, 'Nabídka už na odpověď nečeká.');
        }
        // Stav `expired` nic nenastavuje: uplynulou platnost pozná brána sama, v den firmy (jako `QuoteClaim`).
        if ($seen->lapsedOn(Company::current()->today())) {
            throw new Rejection(self::NOT_AWAITING, 'Platnost nabídky uplynula.');
        }

        return [$quote, $seen];
    }
}
