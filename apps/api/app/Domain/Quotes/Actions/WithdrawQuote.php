<?php

namespace App\Domain\Quotes\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Quotes\CustomerAnswer\CustomerAnswer;
use App\Domain\Quotes\Events\QuoteWithdrawn;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\SentQuotes;
use LogicException;

/**
 * Řemeslník stáhne odeslanou nabídku (#1541): zákazník ji pak nepřijme ani neodmítne
 * ({@see CustomerAnswer::WITHDRAWN}). Stáhnout jde jen nabídku, která čeká na
 * zákazníka (`sent`, i když jí už uplynula platnost); přijatou ne (`quote_closed`),
 * koncept, odmítnutou ani už staženou také ne. Zákazníkovi tahle akce nic neposílá (hranice #1541).
 *
 * Staženou nabídku jde jako odmítnutou upravit a poslat znovu (`EditQuote`, `SendQuote`); nová odeslaná verze
 * ji zase otevře (rozhodnutí implementátora, ticket to neurčuje).
 * Třída rizika jako nastavení firmy: mění, co platí pro zákazníka, proto na potvrzení, dokud to řemeslník
 * nepovolí, a zákazník ji nikdy nespustí.
 */
final readonly class WithdrawQuote implements ConcernsCustomer, ConfirmUntilGranted, CustomerNever, ExpectsVersion, WithoutArea
{
    public const string NOT_SENT = 'quote_not_withdrawable';

    public function __construct(public string $quoteId, public int $expectedVersion) {}

    public function customerId(): string
    {
        return JobCustomer::of(AggregateLookup::find(Quote::class, $this->quoteId)->job_id);
    }

    /**
     * Jde nabídku `$quote` stáhnout? Jen odeslanou, která čeká na zákazníka; stejně ji ověří karta `withdraw_quote`
     * při vzniku (#1541), ať řemeslník neschvaluje, co se nestáhne.
     *
     * @throws Rejection
     */
    public static function assertWithdrawable(Quote $quote): void
    {
        if ($quote->state === Quote::ACCEPTED) {
            throw new Rejection('quote_closed', 'Přijatou nabídku už stáhnout nejde.');
        }
        if ($quote->state !== Quote::SENT) {
            throw new Rejection(self::NOT_SENT, 'Stáhnout jde jen odeslanou nabídku, která čeká na zákazníka.');
        }
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        // Ne `Quote::forChange()`: přijatou odmítne větou o stažení, ne o úpravě.
        $quote = LockedAggregate::find(Quote::class, $this->quoteId);
        AggregateVersion::expect($quote, $this->expectedVersion);
        self::assertWithdrawable($quote);
        $quote->state = Quote::WITHDRAWN;
        // Událost nese verzi, kterou zákazník viděl, ne případný rozpracovaný koncept nad ní.
        $sent = SentQuotes::latest($quote->id) ?? throw new LogicException("Odeslaná nabídka {$quote->id} nemá odeslanou verzi.");

        return $quote->recordChange($context, $sent, QuoteWithdrawn::class);
    }
}
