<?php

namespace App\Domain\Documents\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Company\Company;
use App\Domain\Documents\CreditNotes\CreditNoteContent;
use App\Domain\Documents\CreditNotes\InvoiceCredits;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\Issuance;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Jobs\JobCustomer;
use App\Support\Json\CanonicalJson;
use Carbon\CarbonImmutable;

/**
 * Vystaví koncept dobropisu k vystavené faktuře (CONTEXT: Dobropis; ADR 0003, #54): položky jsou zrcadlo
 * opravovaných položek faktury se zápornými částkami ({@see CreditNoteContent}), číslo z vlastní řady dobropisů,
 * snímek a pečeť dává {@see Issuance} stejně jako u faktury. Faktura se nemění; co po opravě zbývá zaplatit podle
 * dokladů (bez plateb), vrátí akce v `invoice_payable`: částka faktury plus {@see InvoiceCredits::credited()}.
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
 * TODO(#54): návrh dobropisu ke schválení s podpisem (karta), zpráva zákazníkovi a dobropis z věty řemeslníka
 * („U Svobody jsem účtoval o hodinu víc“) jsou část B.
 * TODO(#487): do kontroly účetní se vystavení nespouští na skutečných dokladech.
 * TODO(#296): důvod opravy je volný text řemeslníka a může nést osobní údaje zákazníka; ve vstupu akce
 * (`action_invocations.input`) ho výmaz člověka musí redigovat. Na dokladu zůstává (archivace § 35 ZDPH).
 * TODO(#297): omezení zpracování dokladů se týká i kopie důvodu ve vstupu akce.
 *
 * @phpstan-import-type Correction from CreditNoteContent
 */
final readonly class IssueCreditNote implements AlwaysConfirm, ConcernsCustomer, CustomerNever, ExpectsVersion, RequiresSignature
{
    /**
     * @param  list<Correction>  $corrections  opravené položky faktury ({@see CreditNoteContent::of()})
     * @param  int  $payable  částka k úhradě dobropisu, kterou řemeslník viděl, v haléřích (záporná)
     * @param  string  $reason  důvod opravy (§ 45 ZDPH), jak ho řemeslník zadal; zapečetí se s dokladem
     * @param  int  $dueDays  lhůta splatnosti ve dnech od dne vystavení
     */
    public function __construct(
        public string $documentId,
        public int $expectedVersion,
        public array $corrections,
        public int $payable,
        public string $reason,
        public int $dueDays = PaymentTerms::DEFAULT_DUE_DAYS,
    ) {}

    public function customerId(): string
    {
        return JobCustomer::of(AggregateLookup::find(Document::class, $this->documentId)->job_id);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $document = LockedAggregate::find(Document::class, $this->documentId);
        AggregateVersion::expect($document, $this->expectedVersion);
        if ($document->state !== Document::DRAFT) {
            throw new Rejection('document_already_issued', 'Doklad už je vystavený.');
        }
        // Opravovaný doklad má jen typ, který něco opravuje (`DocumentType::corrects()`, hlídá `CreateDocumentDraft`).
        if ($document->original_document_id === null) {
            throw new Rejection('not_corrective_document', 'Takhle jde vystavit jen doklad, který opravuje jiný doklad.');
        }
        $invoice = AggregateLookup::find(Document::class, $document->original_document_id);
        InvoiceCredits::lock($invoice);

        // Jeden okamžik vystavení pro den opravy i rok řady; sloupec `issued_at` drží celé sekundy.
        $issuedAt = CarbonImmutable::instance(now())->startOfSecond();
        $content = CreditNoteContent::of($invoice, $this->corrections, $this->reason, $this->dueDays, Company::current()->timezone->localDate($issuedAt));
        if ($content->totals->payable !== $this->payable) {
            throw new Rejection('total_changed', 'Částka dobropisu se od náhledu změnila. Podívej se na něj znovu.', ['payable' => $content->totals->payable]);
        }
        $issued = Issuance::issue($context, $document, $content, $issuedAt);
        // TODO(#52): podle dokladů, bez plateb; zbývá zaplatit a stav úhrady počítá `DocumentBilling` (#1410).
        $invoicePayable = is_int($invoice->totals['payable'] ?? null) ? $invoice->totals['payable'] : 0;

        return [...$issued, 'invoice_payable' => ExactAmount::sum([$invoicePayable, InvoiceCredits::credited($invoice)])];
    }

    /**
     * Podpis váže firmu, koncept dobropisu a jeho verzi, opravy, lhůtu, částku k úhradě a důvod opravy, jak ho
     * řemeslník zadal: vystavením se verze posune, takže týž podpis nic dalšího nevystaví, a jiné opravy, jinou
     * částku ani jiný důvod nepodepisuje.
     */
    public function signedMessage(Actor $actor): string
    {
        $corrections = $this->corrections;
        usort($corrections, fn (array $a, array $b) => $a['line'] <=> $b['line']);

        return CanonicalJson::encode([
            'action' => 'issue_credit_note',
            'company_id' => strtolower($actor->companyId ?? ''),
            'document_id' => strtolower($this->documentId),
            'expected_version' => $this->expectedVersion,
            'corrections' => array_map(fn (array $c) => ['line' => $c['line'], 'quantity' => $c['quantity'], 'amount' => $c['amount']], $corrections),
            'due_days' => $this->dueDays,
            'payable' => $this->payable,
            'reason' => $this->reason,
        ]);
    }
}
