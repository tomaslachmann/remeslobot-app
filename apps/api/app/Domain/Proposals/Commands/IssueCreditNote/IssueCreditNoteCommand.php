<?php

namespace App\Domain\Proposals\Commands\IssueCreditNote;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\RejectedMissingAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\IssueCreditNote;
use App\Domain\Documents\CreditNotes\Corrections;
use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\ExplainsMissingAggregate;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Text\Blank;
use Illuminate\Support\Str;

/**
 * Karta „Vystavit dobropis“ (#54, část B1): dobropis k vystavené faktuře řemeslník schválí podpisem zařízení
 * a vystaví ho {@see IssueCreditNote} za něj. Vstup je koncept dobropisu a jeho verze, opravy, částka k úhradě,
 * důvod opravy a lhůta, tedy totéž, co podepisuje přímé vystavení. Návrh, který by nešel vystavit (koncept se
 * mezitím změnil, oprava přes fakturu, jiná částka), nevznikne; všechno ověří tatáž kontrola jako vystavení
 * ({@see IssueCreditNote::prepared()}). Text karty skládá ze vstupu ({@see ComposesText}), takže nemůže říkat jinou
 * částku nebo důvod, než jaký se vystaví. Zbytek k úhradě karta neříká: podpis stav plateb nekryje a mezi kartou
 * a souhlasem se může změnit; po vystavení ho z `invoice_outstanding` akce řekne věta souhlasu ({@see outcomeNote()}).
 *
 * Má-li subjekt návrhu zákazníka (místnost, zakázka), faktura musí být jeho; rozhovor řemeslníka zákazníka nemá
 * a dobropis tam patří firmě jako každý její doklad.
 *
 * Podpis vždy (`requiresSignature`): dobropis vrací zákazníkovi peníze a povolení oblasti ho nenahradí (#275).
 * TODO(#272): PDF dobropisu ke kartě a ke zprávě zákazníkovi; TODO(#277): odeslání dobropisu zákazníkovi. Do té doby
 * karta jen vystaví a věta souhlasu řekne, že zákazníkovi dobropis neodešel (#54, část B3).
 * TODO(#296), TODO(#297): důvod opravy je v payloadu karty i ve vstupu `RaiseProposal`, výmaz osobních údajů ho musí
 * najít i tam.
 */
final readonly class IssueCreditNoteCommand implements ComposesText, ExplainsMissingAggregate, LabelsKind, ReportsOutcome
{
    public const string NAME = 'issue_credit_note';

    /** TODO(#277): s odesláním dokladů říct, kudy dobropis zákazníkovi odešel. */
    private const string OUTCOME = 'Dobropis %s k faktuře %s je vystavený, %s. Zákazníkovi dobropis neodešel.';

    private const string CODE = 'invalid_payload';

    /** Koncept mezitím zmizel (zahozený); věta stejná jako v ověření karty. */
    private const string DRAFT_GONE = 'Koncept dobropisu neexistuje.';

    public function __construct(private Actions $actions, private ProposalSubjects $subjects) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'vystavení dobropisu';
    }

    /**
     * „Vystavit dobropis na -650 Kč k faktuře 2026000015 (Jan Novák) s důvodem opravy „Účtováno o hodinu víc.“?“
     * Částka a důvod ze vstupu, číslo faktury a odběratel z její pečeti.
     */
    public function text(array $input): ?string
    {
        $id = $input['document_id'] ?? null;
        $document = is_string($id) && Str::isUuid($id) ? Document::query()->find($id) : null;
        $invoice = $document?->original_document_id === null ? null : Document::query()->find($document->original_document_id);
        $payable = $input['payable'] ?? null;
        $reason = is_string($input['reason'] ?? null) ? Blank::trimToNull($input['reason']) : null;
        $buyer = $invoice?->buyer_snapshot['name'] ?? null;
        if ($invoice === null || $invoice->state !== Document::ISSUED || ! is_int($payable) || $reason === null || ! is_string($buyer)) {
            return null;
        }
        $payment = IssuedPayment::of($invoice);

        return sprintf('Vystavit dobropis na %s k faktuře %s (%s) s důvodem opravy „%s“?', SpokenAmount::of($payable, $payment->currency), $payment->documentNumber, $buyer, $reason);
    }

    /**
     * „Dobropis D2026000015 k faktuře 2026000015 je vystavený, zbývá zaplatit 14 480 Kč. Zákazníkovi dobropis
     * neodešel.“ Zbytek je z okamžiku vystavení, ne z karty. Zaplacená a pak dobropisovaná faktura má zbytek záporný:
     * věta řekne přeplatek.
     */
    public function outcomeNote(Result $result): ?string
    {
        $id = $result->data['document_id'] ?? null;
        $outstanding = $result->data['invoice_outstanding'] ?? null;
        $credit = is_string($id) && is_int($outstanding) ? Document::query()->find($id) : null;
        $invoice = $credit?->original_document_id === null ? null : Document::query()->find($credit->original_document_id);
        if ($credit === null || $invoice === null) {
            return null;
        }
        $payment = IssuedPayment::of($invoice);
        $rest = $outstanding < 0
            ? 'zákazník už zaplatil o '.SpokenAmount::of(-$outstanding, $payment->currency).' víc'
            : 'zbývá zaplatit '.SpokenAmount::of($outstanding, $payment->currency);

        return sprintf(self::OUTCOME, IssuedPayment::of($credit)->documentNumber, $payment->documentNumber, $rest);
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['document_id', 'expected_version', 'corrections', 'payable', 'reason', 'due_days'], [], self::CODE);
        $id = (string) PayloadFields::id($input, 'document_id', self::CODE);
        $version = PayloadFields::count($input, 'expected_version', self::CODE);
        $payable = is_int($input['payable']) ? $input['payable'] : throw new Rejection(self::CODE, 'Pole payable musí být celé číslo v haléřích.');
        $reason = is_string($input['reason']) ? $input['reason'] : throw new Rejection(self::CODE, 'Pole reason musí být text.');

        $document = Document::query()->find($id) ?? throw new Rejection(self::CODE, 'Koncept dobropisu neexistuje.');
        if ($document->version !== $version) {
            throw new Rejection('stale_version', 'Koncept dobropisu se mezitím změnil.');
        }
        [$invoice] = IssueCreditNote::prepared($document, Corrections::from($input['corrections'], self::CODE), $payable, $reason, PayloadFields::count($input, 'due_days', self::CODE), Company::current()->today());
        $customer = $this->subjects->get($subject->type)->customerId($subject->id);
        if ($customer !== null && strtolower($customer) !== strtolower(DocumentCustomer::of($invoice))) {
            throw new Rejection(self::CODE, 'Faktura nepatří zákazníkovi, u kterého karta vzniká.');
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

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        return $this->actions->run($actor, IssueCreditNote::fromApproved($command), $command->idempotencyKey, $command->signature);
    }

    public function missingAggregate(RejectedMissingAggregate $missing, array $input): ?Rejection
    {
        $draft = $input['document_id'] ?? null;

        return is_string($draft) && $missing->concerns(Document::class, $draft) ? new Rejection(self::CODE, self::DRAFT_GONE) : null;
    }
}
