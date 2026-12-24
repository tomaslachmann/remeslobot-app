<?php

namespace App\Domain\Quotes\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Ceiling\ConcernsJob;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Quotes\CustomerAnswer\CustomerAnswer;
use App\Domain\Quotes\Events\QuoteDeclined;
use App\Domain\Quotes\Quote;

/**
 * Zákazník odmítne verzi nabídky, kterou viděl (#1542), s nepovinným důvodem. Brána je stejná jako u přijetí
 * ({@see CustomerAnswer}): odpovídá jen zákazník nebo kontaktní osoba zakázky přes svůj odkaz, novější odeslaná
 * verze je konflikt a přijatá, stažená, odmítnutá nebo prošlá nabídka odmítnout nejde. Odmítnutí je bez kódu
 * (rozhodnutí orchestrátora v #1542: odkaz je tajný a odmítnutí nikoho nezavazuje).
 *
 * Odmítnutou verzi už přijmout nejde; řemeslník nabídku může upravit a poslat novou verzi (`EditQuote`,
 * `SendQuote`), odesláním důvod zmizí. Důvod je text zákazníka, proto jde do sloupce nabídky, ne do události.
 * Třída rizika jako u přijetí: zákazník přes odkaz akci provede rovnou, co smí, hlídá akce sama.
 *
 * Výmaz člověka důvod z vstupu téhle akce rediguje (`QuotesErasureStep`, #1570) a sloupec `quotes.decline_reason`
 * smaže s odmítnutou nabídkou, nebo ho u nabídky, která zůstane, vyprázdní (#1569). Platí to pro zákazníka zakázky.
 * TODO(#1569): důvod, který napsala kontaktní osoba, po jejím výmazu zůstane v nabídce i ve vstupu příkazu. Dnes to
 * nenastane, odkaz do portálu dostane jen zákazník.
 *
 * Důvod čte detail šuplíku jako `decline_customer_words` a složka
 * myšlení u odmítnutí jako `customer_words` (#1542), v obou jako slova zákazníka.
 */
final readonly class DeclineQuote implements ConcernsCustomer, ConcernsJob, ConfirmUntilGranted, ExpectsVersion, PersonalInput, WithoutArea
{
    /** Nejdelší důvod ve znacích; stejnou mez drží CHECK `quotes_decline_reason_check`. */
    public const int REASON_LIMIT = 1000;

    public const string REASON_TOO_LONG = 'quote_decline_reason_too_long';

    public function __construct(
        public string $quoteId,
        public string $revisionId,
        public ?string $reason = null,
        public ?int $expectedVersion = null,
    ) {}

    public static function personalInput(): array
    {
        return ['reason'];
    }

    public function jobId(): string
    {
        return AggregateLookup::find(Quote::class, $this->quoteId)->job_id;
    }

    public function customerId(): string
    {
        return JobCustomer::of($this->jobId());
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        [$quote, $seen] = CustomerAnswer::open($context, $this->quoteId, $this->revisionId, $this->expectedVersion);
        $reason = trim($this->reason ?? '');
        if (mb_strlen($reason) > self::REASON_LIMIT) {
            throw new Rejection(self::REASON_TOO_LONG, 'Důvod odmítnutí je moc dlouhý.', ['limit' => self::REASON_LIMIT]);
        }
        $quote->state = Quote::DECLINED;
        $quote->decline_reason = $reason === '' ? null : $reason;

        return $quote->recordChange($context, $seen, QuoteDeclined::class);
    }
}
