<?php

namespace App\Domain\Quotes\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Ceiling\ConcernsJob;
use App\Domain\Actions\ConflictException;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Company\Company;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Quotes\Events\QuoteAccepted;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\SentQuotes;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Zákazník přijme verzi nabídky, kterou viděl (ADR 0006, #274): přijetí ukazuje na tu verzi. Když mezitím
 * odešla novější verze, je to konflikt, ne přijetí jiné ceny. Rozpracovaný koncept nad odeslanou verzí
 * přijetí nebrání, zákazník ho nevidí; proto je verze agregátu nepovinná a vazbu hlídá ID verze.
 *
 * Přijme jen zákazník přes odkaz, a to zákazník nebo kontaktní osoba zakázky (`Job::involves`, jako strana
 * termínů `CustomerLinkParty`); zakázku odkazu hlídá strop aktéra (`ConcernsJob`, ADR 0047). Parťák nabídku
 * nikdy nepřijme a ústní souhlas zapsaný řemeslníkem zakladatel neurčil (rozhodnutí orchestrátora 22. 11. 2026,
 * #274), takže jiný aktér dostane odmítnutí. Třída rizika je „závazek“: zákazník přes odkaz akci provede
 * rovnou a co smí, hlídá akce sama.
 *
 * TODO(#274): jednorázový kód z ADR 0005 (část E); do té doby portál přijetí zákazníkovi nenabízí.
 */
final readonly class AcceptQuote implements ConcernsCustomer, ConcernsJob, ConfirmUntilGranted, ExpectsVersion
{
    /** Přijmout smí jen zákazník přes odkaz. */
    public const string CUSTOMER_ONLY = 'quote_acceptance_customer_only';

    /** Nabídka na přijetí nečeká (koncept, už přijatá, odmítnutá, prošlá i po uplynutí `valid_until`). */
    public const string NOT_AWAITING = 'quote_not_awaiting_acceptance';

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
        $actor = $context->actor;
        if ($actor->kind !== ActorKind::CustomerLink || $actor->id === null) {
            throw new Rejection(self::CUSTOMER_ONLY, 'Nabídku přijímá jen zákazník přes svůj odkaz.');
        }
        $quote = LockedAggregate::find(Quote::class, $this->quoteId);
        if ($this->expectedVersion !== null) {
            AggregateVersion::expect($quote, $this->expectedVersion);
        }
        if (! Job::query()->findOrFail($quote->job_id)->involves($actor->id)) {
            throw (new ModelNotFoundException)->setModel(Quote::class, [$quote->id]);
        }
        $seen = SentQuotes::latest($quote->id);
        if ($seen === null) {
            throw new Rejection(self::NOT_AWAITING, 'Nabídka ještě neodešla.');
        }
        if (strtolower($seen->id) !== strtolower($this->revisionId)) {
            // Zákazník viděl jinou než poslední odeslanou verzi: přijetí by se vázalo na cenu, kterou neviděl.
            throw new ConflictException("Nabídka {$quote->id} má novější odeslanou verzi než {$this->revisionId}.");
        }
        if ($quote->state !== Quote::SENT) {
            throw new Rejection(self::NOT_AWAITING, 'Nabídka už na přijetí nečeká.');
        }
        // Stav `expired` zatím nic nenastavuje: uplynulou platnost akce pozná sama, v den firmy (jako `QuoteClaim`).
        if ($seen->lapsedOn(Company::current()->today())) {
            throw new Rejection(self::NOT_AWAITING, 'Platnost nabídky uplynula.');
        }
        $quote->state = Quote::ACCEPTED;
        $quote->accepted_revision_id = $seen->id;
        $quote->accepted_at = now()->toImmutable();

        return $quote->recordChange($context, $seen, QuoteAccepted::class);
    }
}
