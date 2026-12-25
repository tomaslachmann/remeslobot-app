<?php

namespace App\Domain\Quotes\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Ceiling\ConcernsJob;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\JobStatus;
use App\Domain\Quotes\CustomerAnswer\CustomerAnswer;
use App\Domain\Quotes\Events\QuoteAccepted;
use App\Domain\Quotes\JobStatus\QuoteJobStatus;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\SentQuotes;

/**
 * Zákazník přijme verzi nabídky, kterou viděl (ADR 0006, #274): přijetí ukazuje na tu verzi. Když mezitím
 * odešla novější verze, je to konflikt, ne přijetí jiné ceny. Dokud nad odeslanou verzí čeká novější neodeslaná,
 * přijmout ji nejde (zakladatel 25. 12. 2026: „Ne, kdykoli čeká jakákoli novější verze“): po přijetí by novou verzi už
 * nešlo odeslat a třeba schválená sleva by propadla. Odmítnutí nová verze nebrání, odeslat ji jde i po něm. Zákazník
 * verzi agregátu nezná, proto je nepovinná a vazbu hlídá ID verze.
 *
 * Přijme jen zákazník přes odkaz, a to zákazník nebo kontaktní osoba zakázky (`Job::involves`, jako strana
 * termínů `CustomerLinkParty`); zakázku odkazu hlídá strop aktéra (`ConcernsJob`, ADR 0047). Parťák nabídku
 * nikdy nepřijme a ústní souhlas zapsaný řemeslníkem zakladatel neurčil (rozhodnutí orchestrátora 22. 11. 2026,
 * #274), takže jiný aktér dostane odmítnutí. Bránu (aktér, verze, stav, platnost) sdílí s odmítnutím
 * ({@see CustomerAnswer}); staženou nabídku (#1541) odmítne s vlastním kódem {@see CustomerAnswer::WITHDRAWN}.
 * Třída rizika je „závazek“: zákazník přes odkaz akci provede rovnou a co smí, hlídá akce sama. Jednorázový kód
 * před přijetím není (rozhodnutí zakladatele 4. 12. 2026, ADR 0005). Přijetí posune zakázku na „domluveno“, jen dopředu
 * ({@see QuoteJobStatus}, #1534).
 */
final readonly class AcceptQuote implements ConcernsCustomer, ConcernsJob, ConfirmUntilGranted, ExpectsVersion, WithoutArea
{
    /** Přijmout smí jen zákazník přes odkaz. */
    public const string CUSTOMER_ONLY = CustomerAnswer::CUSTOMER_ONLY;

    /** Nabídka na přijetí nečeká (koncept, už přijatá, odmítnutá, prošlá i po uplynutí `valid_until`). */
    public const string NOT_AWAITING = CustomerAnswer::NOT_AWAITING;

    /** Nad odeslanou verzí čeká novější, ještě neodeslaná: starou zákazník nepřijme. */
    public const string NEWER_VERSION = 'quote_newer_version_waiting';

    public function __construct(
        public string $quoteId,
        public string $revisionId,
        public ?int $expectedVersion = null,
    ) {}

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
        $job = QuoteJobStatus::lockJob($this->quoteId);
        [$quote, $seen] = CustomerAnswer::open($context, $this->quoteId, $this->revisionId, $this->expectedVersion);
        if (SentQuotes::withNewerVersion([$quote->id]) !== []) {
            throw new Rejection(self::NEWER_VERSION, 'Řemeslník nabídku upravuje, na odeslání čeká novější verze.');
        }
        $quote->state = Quote::ACCEPTED;
        $quote->accepted_revision_id = $seen->id;
        $quote->accepted_at = now()->toImmutable();

        $accepted = $quote->recordChange($context, $seen, QuoteAccepted::class);
        QuoteJobStatus::advance($context, $job, JobStatus::Agreed);

        return $accepted;
    }
}
