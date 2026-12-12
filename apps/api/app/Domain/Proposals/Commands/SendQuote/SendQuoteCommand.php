<?php

namespace App\Domain\Proposals\Commands\SendQuote;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\RejectedMissingAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Person;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\ExplainsMissingAggregate;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Support\Time\SpokenTime;
use Illuminate\Support\Str;

/**
 * Karta „Poslat nabídku?“ (#1531, story #47): verzi nabídky řemeslník schválí podpisem zařízení a {@see SendQuote} ji za
 * něj odešle. Vstup je nabídka a verze agregátu (`quote_id`, `expected_version`), tedy totéž, co podepisuje přímé
 * odeslání; verze agregátu váže i obsah, protože každá úprava ji posune. Text karty (komu, částka k úhradě, platnost)
 * skládá kód z poslední verze nabídky ({@see ComposesText}). Karta, kterou by odeslání odmítlo (verze se mezitím
 * změnila, je odeslaná, má odhad sazby DPH, nabídka je přijatá), ani karta nabídky s uplynulou platností nevznikne; nová verze konceptu starou kartu
 * nahradí (`REPLACING quote_id` v nástroji `send_quote`), starý souhlas propadne na verzi agregátu.
 *
 * Podpis vždy (`requiresSignature`): odeslaná cena zavazuje a povolení oblasti podpis nenahradí (zakladatel
 * 21. 11. 2026: „Podpis vždy (Recommended)“; {@see SendQuote} nenese `GrantReplacesSignature`).
 * Má-li subjekt návrhu zákazníka (místnost, zakázka), nabídka musí být jeho zakázky. Zákazník nabídky neposílá.
 *
 * Platnost se ověří při vzniku karty i znovu při souhlasu: karta schválená až po konci platnosti nabídku neodešle.
 *
 * TODO(#1530): po odeslání poslat zákazníkovi zprávu s odkazem do portálu ({@see self::execute()}), text karty a věta
 * souhlasu pak řeknou kanál; do té doby věta souhlasu říká, že zpráva neodešla.
 */
final readonly class SendQuoteCommand implements ComposesText, ExplainsMissingAggregate, LabelsKind, ReportsOutcome
{
    public const string NAME = 'send_quote';

    /** Text karty: částka k úhradě s větou o dani, komu a platnost. */
    private const string TEXT = 'Poslat nabídku na %s (%s)%s?';

    /** Platnost v textu karty a ve větě souhlasu. */
    private const string VALID = ' s platností do %s';

    /** TODO(#1530): se zprávou s odkazem říct, kudy nabídka zákazníkovi odchází. */
    private const string OUTCOME = 'Nabídka na %s (%s) je odeslaná%s. Zprávu s odkazem na ni zákazník zatím nedostal.';

    private const string CODE = 'invalid_payload';

    /** Platnost uplynula; stejná věta při vzniku karty i při souhlasu. */
    private const string LAPSED = 'Platnost nabídky už uplynula.';

    /** Nabídka mezitím zmizela (smazaný koncept); věta stejná jako v ověření karty. */
    private const string QUOTE_GONE = 'Nabídka neexistuje.';

    public function __construct(private Actions $actions, private ProposalSubjects $subjects) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'odeslání nabídky';
    }

    /** „Poslat nabídku na 34 800 Kč (Jan Novák, 777 123 456) s platností do 10. ledna?“ z poslední verze nabídky. */
    public function text(array $input): ?string
    {
        $quote = self::quote($input['quote_id'] ?? null);
        $revision = $quote?->latestRevision();
        $payable = $revision?->spokenPayable();
        if ($quote === null || $revision === null || $payable === null) {
            return null;
        }

        return sprintf(self::TEXT, $payable, self::customer($quote), self::validity($revision));
    }

    /** „Nabídka na 34 800 Kč (Jan Novák, 777 123 456) je odeslaná s platností do 10. ledna. …“ z odeslané verze. */
    public function outcomeNote(Result $result): ?string
    {
        $quote = self::quote($result->data['quote_id'] ?? null);
        $id = $result->data['revision_id'] ?? null;
        $revision = $quote === null || ! is_string($id) ? null : QuoteRevision::query()->find($id);
        $payable = $revision?->spokenPayable();
        if ($quote === null || $revision === null || $payable === null) {
            return null;
        }

        return sprintf(self::OUTCOME, $payable, self::customer($quote), self::validity($revision));
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['quote_id', 'expected_version'], [], self::CODE);
        $id = (string) PayloadFields::id($input, 'quote_id', self::CODE);
        $version = PayloadFields::count($input, 'expected_version', self::CODE);

        $quote = Quote::query()->find($id) ?? throw new Rejection(self::CODE, self::QUOTE_GONE);
        if ($quote->version !== $version) {
            throw new Rejection('stale_version', 'Nabídka se mezitím změnila.');
        }
        $customer = $this->subjects->get($subject->type)->customerId($subject->id);
        if ($customer !== null && strtolower($customer) !== strtolower(JobCustomer::of($quote->job_id))) {
            throw new Rejection(self::CODE, 'Nabídka nepatří zákazníkovi, u kterého karta vzniká.');
        }
        if ($quote->state === Quote::ACCEPTED) {
            throw new Rejection('quote_closed', 'Přijatou nabídku už poslat znovu nejde. Vícepráce patří do nové nabídky.');
        }
        $revision = $quote->latestRevision();
        SendQuote::assertSendable($revision);
        $lapsed = self::lapsed($revision);
        if ($lapsed !== null) {
            throw $lapsed;
        }
    }

    public function requiresSignature(): bool
    {
        return true;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    /**
     * Platnost se ověří znovu: karta schválená po konci platnosti by odeslala nabídku, kterou zákazník nemůže přijmout
     * (`SendQuote` sám platnost nehlídá). Smazaný koncept tu projde a odmítne ho až akce ({@see self::missingAggregate()}).
     *
     * TODO(#1530): po úspěšném odeslání poslat zprávu s odkazem do portálu přes `PortalMessages::send()` jako faktura
     * a dobropis: zpráva běží v uloženém bodě a odeslání verze nikdy nevrací. Zpráva, která neodejde (zákaz kontaktu,
     * kanál nejde doručit), nechá verzi odeslanou a věta souhlasu řekne proč (rozhodnutí 12. 12. 2026 v review #1950);
     * karta pak ponese kanál jako `issue_invoice`.
     */
    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        $quote = self::quote($command->input['quote_id'] ?? null);
        $lapsed = $quote === null ? null : self::lapsed($quote->latestRevision());
        if ($lapsed !== null) {
            return Result::rejected($lapsed);
        }

        return $this->actions->run($actor, SendQuote::fromApproved($command), $command->idempotencyKey, $command->signature);
    }

    public function missingAggregate(RejectedMissingAggregate $missing, array $input): ?Rejection
    {
        $quote = $input['quote_id'] ?? null;

        return is_string($quote) && $missing->concerns(Quote::class, $quote) ? new Rejection(self::CODE, self::QUOTE_GONE) : null;
    }

    /** Rozhodnuto implementací: nabídku s uplynulou platností karta neposílá, zákazník by ji nemohl přijmout. */
    private static function lapsed(QuoteRevision $revision): ?Rejection
    {
        return $revision->lapsedOn(Company::current()->today()) ? new Rejection('quote_validity_lapsed', self::LAPSED) : null;
    }

    private static function quote(mixed $id): ?Quote
    {
        return is_string($id) && Str::isUuid($id) ? Quote::query()->find($id) : null;
    }

    /** Zákazník zakázky nabídky, jak ho ukazují karty (jméno a kontakt). */
    private static function customer(Quote $quote): string
    {
        return Person::query()->with('identifiers')->findOrFail(JobCustomer::of($quote->job_id))->cardLabel();
    }

    private static function validity(QuoteRevision $revision): string
    {
        $until = $revision->validUntil();

        return $until === null ? '' : sprintf(self::VALID, SpokenTime::date($until));
    }
}
