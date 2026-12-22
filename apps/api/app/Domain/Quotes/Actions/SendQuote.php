<?php

namespace App\Domain\Quotes\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\JobStatus;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Quotes\Events\QuoteSent;
use App\Domain\Quotes\JobStatus\QuoteJobStatus;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Support\Json\CanonicalJson;

/**
 * Zafixuje koncept jako odeslanou verzi a zapíše událost. Doručení a zákaznický portál řeší #274 a #47;
 * tato doménová akce sama žádný kanál nevolá. Odeslání zafixuje cenu pro zákazníka a nejde vrátit, proto
 * vždy chce podpis zařízení a povolení oblasti ho nenahradí (zakladatel 21. 11. 2026: „Podpis vždy
 * (Recommended)“, ADR 0033 a 0042): akce nenese `GrantReplacesSignature`.
 * Třída rizika (na potvrzení, dokud řemeslník oblast nepovolí) plyne z podpisu, značku nepotřebuje.
 * Verzi s odhadnutou sazbou DPH neodešle (`quote_incomplete`, #1528), obdobně jako vystavení faktury
 * (`document_incomplete`, #1488): zákazník by dostal cenu se sazbou, kterou nikdo neřekl.
 * Odeslání posune zakázku na „nabídnuto“, jen dopředu ({@see QuoteJobStatus}, #1534). K zakázce vymazaného zákazníka
 * nabídku neodešle, ani k dokončené (`person_erased`, #296).
 *
 * Ke schválení s podpisem ji nabízí karta `send_quote` ({@see self::fromApproved()}, #1531): podepsaná je pak zpráva
 * souhlasu s kartou, jinak obsah akce.
 */
final readonly class SendQuote implements ConcernsCustomer, CustomerNever, ExpectsVersion, RequiresSignature, WithoutArea
{
    /** @param  string|null  $approvedMessage  zpráva podepsaná při souhlasu s kartou ({@see self::fromApproved()}) */
    private function __construct(public string $quoteId, public int $expectedVersion, public ?string $approvedMessage = null) {}

    /** Přímé odeslání: zařízení podepisuje obsah akce. */
    public static function direct(string $quoteId, int $expectedVersion): self
    {
        return new self($quoteId, $expectedVersion);
    }

    /**
     * Odeslání ze schválené karty `send_quote`: vstup i podepsaná zpráva jsou z téhož návrhu, takže souhlas nejde
     * přenést na jinou nabídku ani verzi. Vstup ověřil modul příkazu při vzniku karty.
     */
    public static function fromApproved(ApprovedCommand $command): self
    {
        /** @var array{quote_id: string, expected_version: int} $input */
        $input = $command->input;

        return new self($input['quote_id'], $input['expected_version'], $command->signedMessage());
    }

    /**
     * Jde verzi `$revision` nabídky odeslat? Neodeslaná a bez odhadnuté sazby DPH; stejně ji ověří karta `send_quote`
     * při vzniku, ať řemeslník neschvaluje, co neodejde.
     *
     * @throws Rejection
     */
    public static function assertSendable(QuoteRevision $revision): void
    {
        if ($revision->sent_at !== null) {
            throw new Rejection('quote_already_sent', 'Tahle verze už byla odeslána.');
        }
        $estimated = array_values(array_filter($revision->lines(), fn (array $line) => $line['vat_estimated'] === true));
        if ($estimated !== []) {
            throw new Rejection('quote_incomplete', 'Nabídku nejde odeslat, dokud u každé položky není jasná sazba DPH.', ['unknown_lines' => array_column($estimated, 'position')]);
        }
    }

    public function customerId(): string
    {
        return JobCustomer::of(AggregateLookup::find(Quote::class, $this->quoteId)->job_id);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $job = QuoteJobStatus::lockJob($this->quoteId);
        JobCustomer::refuseReopening($job);
        $quote = Quote::forChange($this->quoteId, $this->expectedVersion);
        $revision = $quote->latestRevision();
        self::assertSendable($revision);
        $revision->sent_at = now();
        $revision->save();
        $quote->state = Quote::SENT;
        // Důvod odmítnutí patří odmítnuté verzi; nová odeslaná verze čeká na novou odpověď.
        $quote->decline_reason = null;
        $sent = $quote->recordChange($context, $revision, QuoteSent::class);
        QuoteJobStatus::advance($context, $job, JobStatus::Quoted);

        return $sent;
    }

    /**
     * Podpis váže firmu, nabídku a verzi agregátu, kterou řemeslník viděl: odesláním se verze posune,
     * takže týž podpis druhé odeslání ani odeslání pozdější úpravy neprovede.
     */
    public function signedMessage(Actor $actor): string
    {
        return $this->approvedMessage ?? CanonicalJson::encode([
            'action' => 'send_quote',
            'company_id' => strtolower($actor->companyId ?? ''),
            'quote_id' => strtolower($this->quoteId),
            'expected_version' => $this->expectedVersion,
        ]);
    }
}
