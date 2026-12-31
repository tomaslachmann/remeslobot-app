<?php

namespace App\Domain\Proposals\Commands\IssueCreditNote;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\RejectedMissingAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Messages\PortalLinkSharing;
use App\Domain\CustomerPortal\Messages\PortalMessageOutcome;
use App\Domain\Documents\Actions\IssueCreditNote;
use App\Domain\Documents\CreditNotes\Corrections;
use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Customer\ErasedCustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\Documents\Messages\Issued\CreditNoteIssuedTemplate;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\ExplainsMissingAggregate;
use App\Domain\Proposals\Commands\InformsCustomer;
use App\Domain\Proposals\Commands\IssuesDocument;
use App\Domain\Proposals\Commands\IssuesDraftInPlace;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\Outcome\IssuedDocumentMessage;
use App\Domain\Proposals\Commands\Outcome\PortalMessageWording;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\PayloadForModel;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\RefuseOutbound;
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
 *
 * Jeden souhlas dobropis vystaví a pošle zákazníkovi (#1447) stejnou cestou jako fakturu (`IssueInvoiceCommand`, #277):
 * zprávu šablonou {@see CreditNoteIssuedTemplate} s odkazem do portálu, kde je dobropis i jeho PDF (#1451), zařadí
 * {@see IssuedDocumentMessage::send()} v téže transakci kanálem z karty. Text karty kanál říká, bez kanálu proč
 * dobropis neodejde (`preview.unsent` jako u faktury: zákaz kontaktu, žádný kontakt); věta souhlasu řekne, kudy odkaz
 * odchází, nebo proč neodešel ({@see IssuedDocumentMessage::note()}). Neodeslaná zpráva vystavení nevrací; dobropis se vystaví hned a zpráva
 * odejde, kdy řekl řemeslník na kartě (#2550).
 * Důvod opravy a text karty vyprázdní výmaz zákazníka; u zákazníka vymazaného už dřív (#297) hned vystavení
 * ({@see IssueCreditNote}). Karta zůstane vyřízená, s číslem a PDF dobropisu.
 */
final readonly class IssueCreditNoteCommand implements ComposesText, ExplainsMissingAggregate, InformsCustomer, IssuesDocument, LabelsKind, PayloadForModel, ReportsOutcome
{
    use IssuesDraftInPlace;

    public const string NAME = 'issue_credit_note';

    /** Pole vstupu karty; `preview` nese jen `unsent`, proč dobropis bez kanálu neodejde (týž tvar jako karta faktury). */
    public const array FIELDS = ['document_id', 'expected_version', 'corrections', 'payable', 'reason', 'due_days', 'channel', 'preview'];

    /** Text karty bez konce: částka, faktura s odběratelem ({@see self::BUYER}) a důvod opravy. */
    private const string TEXT = 'Vystavit dobropis na %s k faktuře %s%s s důvodem opravy „%s“';

    /** Odběratel za číslem faktury; u dokladu vymazaného chybí, jeho jméno zůstává jen na dokladu (#297). */
    private const string BUYER = ' (%s)';

    /** Konec textu karty s kanálem, kterým dobropis po vystavení odejde (slovo kanálu z modulu kanálu). */
    private const string TEXT_SENDS = ' a poslat ho zákazníkovi %s?';

    /** Konec textu karty bez kanálu podle kódu `preview.unsent`. */
    private const array TEXTS_UNSENT = [
        PortalMessageOutcome::NO_CONTACT => '? Zákazníkovi ho nemám kudy poslat.',
        PortalMessageOutcome::UNREACHABLE => '? Zákazníkovi ho teď'.PortalLinkSharing::CANNOT_SEND,
        PortalMessageOutcome::CUSTOMER_REFUSED => '? Zákazník řekl, ať mu nepíšeme, takže ho jen vystavím.',
    ];

    private const string OUTCOME = 'Dobropis %s k faktuře %s je vystavený, %s.';

    /** Zpráva je zařazená, ne nutně doručená: „odchází“. */
    private const string SENT = ' Odkaz na něj odchází zákazníkovi %s.';

    /** Zpráva čeká na dobu zpráv: kanál a kdy odejde. */
    private const string HELD = ' Odkaz na něj odejde zákazníkovi %s %s.';

    /** Proč zpráva s dobropisem neodešla, podle kódu {@see PortalMessageOutcome}; jiný kód je {@see self::FAILED}. */
    private const array UNSENT = [
        PortalMessageOutcome::CUSTOMER_REFUSED => ' Zákazníkovi neodešel: řekl, ať mu nepíšeme.',
        PortalMessageOutcome::NO_CONTACT => ' Zákazníkovi neodešel: nemá kontakt, kudy mu ho poslat.',
        PortalMessageOutcome::UNREACHABLE => ' Zákazníkovi neodešel'.PortalLinkSharing::NOT_SENT,
        RefuseOutbound::UNREACHABLE_CHANNEL => ' Zákazníkovi neodešel: kanálem z karty mu ho teď doručit nejde.',
        PortalMessageOutcome::REACHABLE_SINCE_CARD => ' Zákazníkovi neodešel: když karta vznikla, nebylo kudy mu ho poslat. Teď už mu psát jde.',
        OutboundStatus::Undone->value => ' Odkaz na něj zákazníkovi neodešel: zpráva byla před odesláním vrácena.',
        OutboundStatus::Withdrawn->value => ' Odkaz na něj zákazníkovi neodešel: zpráva byla před odesláním stažena.',
    ];

    private const string FAILED = ' Zákazníkovi neodešel, poslat ho nešlo.';

    private const string CODE = 'invalid_payload';

    /** Koncept mezitím zmizel (zahozený); věta stejná jako v ověření karty. */
    private const string DRAFT_GONE = 'Koncept dobropisu neexistuje.';

    public function __construct(private Actions $actions, private ProposalSubjects $subjects, private Channels $channels, private IssuedDocumentMessage $message) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'vystavení dobropisu';
    }

    /**
     * „Vystavit dobropis na -650 Kč k faktuře 2026000015 (Jan Novák) s důvodem opravy „Účtováno o hodinu víc.“ a poslat
     * ho zákazníkovi SMS?“ Částka, důvod a kanál ze vstupu, číslo faktury a odběratel z její pečeti; bez kanálu řekne,
     * proč dobropis neodejde (`preview.unsent`). Neznámý kanál nebo důvod text nemá. U dokladu vymazaného zákazníka
     * ({@see ErasedCustomerDocuments}) karta odběratele nejmenuje.
     */
    public function text(array $input): ?string
    {
        $id = $input['document_id'] ?? null;
        $document = is_string($id) && Str::isUuid($id) ? Document::query()->find($id) : null;
        $invoice = $document?->original_document_id === null ? null : Document::query()->find($document->original_document_id);
        $payable = $input['payable'] ?? null;
        $reason = is_string($input['reason'] ?? null) ? Blank::trimToNull($input['reason']) : null;
        $buyer = $invoice?->buyer_snapshot['name'] ?? null;
        $ending = $this->ending($input);
        if ($invoice === null || $invoice->state !== Document::ISSUED || ! is_int($payable) || $reason === null || ! is_string($buyer) || $ending === null) {
            return null;
        }
        $payment = IssuedPayment::of($invoice);
        $named = ErasedCustomerDocuments::includes($invoice) ? '' : sprintf(self::BUYER, $buyer);

        return sprintf(self::TEXT, SpokenAmount::of($payable, $payment->currency), $payment->documentNumber, $named, $reason).$ending;
    }

    /**
     * „Dobropis D2026000015 k faktuře 2026000015 je vystavený, zbývá zaplatit 14 480 Kč. Odkaz na něj odchází
     * zákazníkovi SMS.“ Zbytek je z okamžiku vystavení, ne z karty. Zaplacená a pak dobropisovaná faktura má zbytek
     * záporný: věta řekne přeplatek. O zprávě zákazníkovi řekne {@see IssuedDocumentMessage::note()}.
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

        $note = $this->message->note($credit, new PortalMessageWording(self::SENT, self::UNSENT, self::FAILED, self::HELD));

        return sprintf(self::OUTCOME, IssuedPayment::of($credit)->documentNumber, $payment->documentNumber, $rest).$note;
    }

    /** Částka dobropisu a slevy jednotlivých oprav v korunách. */
    public function payloadForModel(array $payload): array
    {
        $corrections = $payload['corrections'] ?? null;

        return SpokenAmount::fields([
            ...$payload,
            'corrections' => is_array($corrections) ? array_map(fn (mixed $correction): mixed => is_array($correction) ? SpokenAmount::fields($correction, ['amount']) : $correction, $corrections) : $corrections,
        ], ['payable']);
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, self::FIELDS, [], self::CODE);
        if (! is_array($input['preview']) || array_keys($input['preview']) !== ['unsent']) {
            throw new Rejection(self::CODE, 'Pole preview nese jen unsent.');
        }
        if ($this->ending($input) === null) {
            throw new Rejection(self::CODE, 'Neznámý kanál odeslání nebo důvod, proč dobropis neodejde.');
        }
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

    public function messageWindows(array $input): array
    {
        $draft = ($input['channel'] ?? null) === null || ! is_string($input['document_id'] ?? null) ? null : Document::query()->find($input['document_id']);

        return $draft === null ? [] : [$this->message->window($draft)];
    }

    /** Dobropis nemluví o žádném čase, který by čekáním zmeškal. */
    public function mustKnowBy(array $input): array
    {
        return [];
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
        $issued = $this->actions->run($actor, IssueCreditNote::fromApproved($command), $command->idempotencyKey, $command->signature);

        return $issued->ok() ? $this->message->send($issued, $actor, $command) : $issued;
    }

    public function missingAggregate(RejectedMissingAggregate $missing, array $input): ?Rejection
    {
        $draft = $input['document_id'] ?? null;

        return is_string($draft) && $missing->concerns(Document::class, $draft) ? new Rejection(self::CODE, self::DRAFT_GONE) : null;
    }

    /**
     * Konec textu karty podle kanálu: s kanálem ho říká, bez něj důvod `preview.unsent`; `null`, když kanál registr
     * nezná, důvod kód nezná, nebo vstup nese obojí či nic.
     *
     * @param  array<string, mixed>  $input
     */
    private function ending(array $input): ?string
    {
        $channel = $input['channel'] ?? null;
        $unsent = data_get($input, 'preview.unsent');
        $wording = new PortalMessageWording(self::TEXT_SENDS, self::TEXTS_UNSENT, null);

        return $channel !== null && $unsent !== null ? null : $wording->phrase($this->channels, $channel, $unsent);
    }
}
