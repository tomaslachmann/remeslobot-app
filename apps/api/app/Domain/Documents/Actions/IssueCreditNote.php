<?php

namespace App\Domain\Documents\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Company\Company;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\CreditNotes\CreditNoteContent;
use App\Domain\Documents\CreditNotes\InvoiceCredits;
use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\Issuance;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\PersonErasure\CorrectionReasons;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Support\Json\CanonicalJson;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

/**
 * Vystaví koncept dobropisu k vystavené faktuře (CONTEXT: Dobropis; ADR 0003, #54): položky jsou zrcadlo
 * opravovaných položek faktury se zápornými částkami ({@see CreditNoteContent}), číslo z vlastní řady dobropisů,
 * snímek a pečeť dává {@see Issuance} stejně jako u faktury. Faktura se nemění; co po opravě zbývá zaplatit (platby
 * i dobropisy), vrátí akce v `invoice_outstanding` podle {@see DocumentBilling::outstanding()}.
 *
 * Dobropis vrací peníze zákazníkovi, proto vždy potvrzení a podpis zařízení a povolení oblasti podpis nenahradí
 * (#275, review #509: nikdy `GrantReplacesSignature`). Řemeslník podepisuje opravy, důvod opravy, lhůtu a částku
 * k úhradě, kterou viděl; jiná částka je `total_changed`. Důvod opravy je povinný (`missing_correction_reason`).
 * Dobropisy nesmějí opravit víc, než je na položce faktury (`credit_exceeds_invoice`), a oprava musí částku
 * snížit (`invalid_correction`).
 * Všechna odmítnutí přijdou dřív, než se vezme číslo.
 *
 * Koncept faktury se dobropisem neopravuje: koncept dobropisu jde založit jen k vystavené faktuře
 * (`CreateDocumentDraft`, `invalid_original`).
 * Ke schválení s podpisem ho nabízí karta `issue_credit_note` ({@see self::fromApproved()}): podepsaná je pak zpráva
 * souhlasu s kartou, jinak obsah akce ({@see self::direct()}); zvenku jinou zprávu předat nejde.
 * Z věty řemeslníka („U Svobody jsem účtoval o hodinu víc“) ho navrhuje nástroj `propose_credit_note`; zákazníkovi
 * ho po vystavení pošle příkaz karty (#1447), tato akce nic neposílá.
 * TODO(#487): do kontroly účetní se vystavení nespouští na skutečných dokladech.
 * Důvod opravy je volný text řemeslníka a může nést osobní údaj zákazníka. Na dokladu zůstává (archivace § 35 ZDPH), ze
 * vstupu akce ({@see PersonalInput}) a z karty ho vyprázdní výmaz zákazníka; u zákazníka vymazaného už dřív
 * ({@see CorrectionReasons::forgetIssued()}, #297) hned vystavení.
 *
 * Zámky: zákazník sdíleně, pak dobropis, jako u sloučení a výmazu (člověk před svými věcmi).
 *
 * @phpstan-import-type Correction from CreditNoteContent
 */
final readonly class IssueCreditNote implements AlwaysConfirm, ConcernsCustomer, CustomerNever, ExpectsVersion, PersonalInput, RequiresSignature, WithoutArea
{
    /**
     * @param  list<Correction>  $corrections  opravené položky faktury ({@see CreditNoteContent::of()})
     * @param  int  $payable  částka k úhradě dobropisu, kterou řemeslník viděl, v haléřích (záporná)
     * @param  string  $reason  důvod opravy (§ 45 ZDPH), jak ho řemeslník zadal; zapečetí se s dokladem
     * @param  int  $dueDays  lhůta splatnosti ve dnech od dne vystavení
     */
    private function __construct(
        public string $documentId,
        public int $expectedVersion,
        public array $corrections,
        public int $payable,
        public string $reason,
        public int $dueDays = PaymentTerms::DEFAULT_DUE_DAYS,
        public ?string $approvedMessage = null,
    ) {}

    /**
     * Přímé vystavení: zařízení podepisuje obsah akce.
     *
     * @param  list<Correction>  $corrections
     */
    public static function direct(string $documentId, int $expectedVersion, array $corrections, int $payable, string $reason, int $dueDays = PaymentTerms::DEFAULT_DUE_DAYS): self
    {
        return new self($documentId, $expectedVersion, $corrections, $payable, $reason, $dueDays);
    }

    /**
     * Vystavení ze schválené karty `issue_credit_note`: vstup i podepsaná zpráva jsou z téhož návrhu, takže souhlas
     * nejde přenést na jiný dobropis. Vstup ověřil modul příkazu při vzniku karty.
     */
    public static function fromApproved(ApprovedCommand $command): self
    {
        /** @var array{document_id: string, expected_version: int, corrections: list<Correction>, payable: int, reason: string, due_days: int} $input */
        $input = $command->input;

        return new self($input['document_id'], $input['expected_version'], $input['corrections'], $input['payable'], $input['reason'], $input['due_days'], $command->signedMessage());
    }

    public function customerId(): string
    {
        return DocumentCustomer::of(AggregateLookup::find(Document::class, $this->documentId));
    }

    public static function personalInput(): array
    {
        return ['reason'];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        UnmergedPerson::shareCurrent($this->customerId());
        $document = LockedAggregate::find(Document::class, $this->documentId);
        AggregateVersion::expect($document, $this->expectedVersion);
        // Jeden okamžik vystavení pro den opravy i rok řady; sloupec `issued_at` drží celé sekundy.
        $issuedAt = CarbonImmutable::instance(now())->startOfSecond();
        [$invoice, $content] = self::prepared($document, $this->corrections, $this->payable, $this->reason, $this->dueDays, Company::current()->timezone->localDate($issuedAt));
        $issued = Issuance::issue($context, $document, $content, $issuedAt);
        app(CorrectionReasons::class)->forgetIssued($context, $document);

        return [...$issued, 'invoice_outstanding' => DocumentBilling::outstanding($invoice)];
    }

    /**
     * Obsah dobropisu z konceptu `$document` po všech kontrolách vystavení, ještě bez čísla: koncept opravného
     * dokladu, opravy v mezích faktury, důvod opravy a částka k úhradě, kterou řemeslník viděl. Zamkne dobropisy
     * faktury do konce transakce. Stejně ho ověří karta `issue_credit_note` při vzniku.
     *
     * @param  list<Correction>  $corrections
     * @return array{Document, DocumentContent} opravovaná faktura a obsah dobropisu
     *
     * @throws Rejection
     */
    public static function prepared(Document $document, array $corrections, int $payable, string $reason, int $dueDays, LocalDate $day): array
    {
        if ($document->state !== Document::DRAFT) {
            throw new Rejection('document_already_issued', 'Doklad už je vystavený.');
        }
        // Opravovaný doklad má jen typ, který něco opravuje (`DocumentType::corrects()`, hlídá `CreateDocumentDraft`).
        if ($document->original_document_id === null) {
            throw new Rejection('not_corrective_document', 'Takhle jde vystavit jen doklad, který opravuje jiný doklad.');
        }
        $invoice = AggregateLookup::find(Document::class, $document->original_document_id);
        InvoiceCredits::lock($invoice);
        $content = CreditNoteContent::of($invoice, $corrections, $reason, $dueDays, $day);
        if ($content->totals->payable !== $payable) {
            throw new Rejection('total_changed', 'Částka dobropisu se od náhledu změnila.', ['payable' => $content->totals->payable]);
        }

        return [$invoice, $content];
    }

    /**
     * Podpis váže firmu, koncept dobropisu a jeho verzi, opravy, lhůtu, částku k úhradě a důvod opravy, jak ho
     * řemeslník zadal: vystavením se verze posune, takže týž podpis nic dalšího nevystaví, a jiné opravy, jinou
     * částku ani jiný důvod nepodepisuje.
     */
    public function signedMessage(Actor $actor): string
    {
        if ($this->approvedMessage !== null) {
            return $this->approvedMessage;
        }
        $corrections = $this->corrections;
        usort($corrections, fn (array $a, array $b) => $a['line'] <=> $b['line']);

        return CanonicalJson::encode([
            'action' => 'issue_credit_note',
            'company_id' => strtolower($actor->companyId ?? ''),
            'document_id' => strtolower($this->documentId),
            'expected_version' => $this->expectedVersion,
            'corrections' => array_map(fn (array $c) => ['line' => $c['line'], 'quantity' => $c['quantity'], 'amount' => $c['amount'], 'amount_vat' => $c['amount_vat'] ?? null], $corrections),
            'due_days' => $this->dueDays,
            'payable' => $this->payable,
            'reason' => $this->reason,
        ]);
    }
}
