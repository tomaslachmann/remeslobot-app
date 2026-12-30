<?php

namespace App\Domain\Proposals\Commands\IssueInvoice;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\RejectedMissingAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\CustomerPortal\Messages\PortalLinkSharing;
use App\Domain\CustomerPortal\Messages\PortalMessageOutcome;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Proposals\CardPreview\SpokenCardPreview;
use App\Domain\Proposals\Commands\ActsUnderAgreement;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesFacts;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\ExplainsMissingAggregate;
use App\Domain\Proposals\Commands\GrantedByAgreement;
use App\Domain\Proposals\Commands\InformsCustomer;
use App\Domain\Proposals\Commands\IssuesDocument;
use App\Domain\Proposals\Commands\IssuesDraftInPlace;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\Outcome\IssuedDocumentMessage;
use App\Domain\Proposals\Commands\Outcome\PortalMessageWording;
use App\Domain\Proposals\Commands\ReportsUnseen;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\PayloadForModel;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Morning\MorningSend;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\RefuseOutbound;
use App\Domain\Rules\Authorization\TypeAuthorization;
use App\Support\Json\CanonicalJson;
use App\Support\Time\SpokenTime;

/**
 * Karta „Vystavit a poslat“ (#1160, story #51; zakladatel 25. 11. 2026: „Vystavit a poslat (Doporučeno)“): koncept
 * faktury řemeslník schválí podpisem zařízení a {@see IssueDocument} ho za něj vystaví. Vstup je koncept a jeho verze,
 * částka k úhradě a otisk náhledu, způsob platby, lhůta, účet, kanál a náhled pro kartu ({@see InvoiceCardInput}),
 * tedy totéž, co podepisuje přímé vystavení. Karta s jiným náhledem, než jaký koncept dnes dává, nevznikne
 * (`total_changed`, `preview_changed`); text karty skládá ze vstupu ({@see ComposesText}).
 *
 * Karta vznikne nad každým konceptem faktury s položkami, i když se zatím nevystaví (rozhodnutí orchestrátora
 * 26. 11. 2026 v review #1652): co vystavení brání (odhad sazby, chybějící údaje stran, účet), nese karta jako seznam
 * `preview.blockers` a Bára ho dostane hned při vzniku karty, aby se doptala před souhlasem. Souhlas s nevyřešeným
 * důvodem vystavení stejně odmítne; důvod pak přijde ve větě souhlasu („Schváleno, ale nešlo to: …“), návrh skončí
 * `failed` a koncept zůstane. Odběratele z karty vystavení porovná znovu (`IssueDocument::fromApproved()`).
 *
 * Souhlas řemeslníka chce podpis vždy (`requiresSignature`). Nahradí ho jen dohoda „faktury vystavuj sama“, kterou
 * podepsal ({@see GrantedByAgreement}, #1617): fakturu pak vystaví parťák za něj pod povolením oblasti
 * ({@see self::issuer()}) a zbytek proběhne stejně jako po podpisu.
 * Má-li subjekt návrhu zákazníka (místnost, zakázka), koncept musí být jeho zakázky. Zákazník doklady nevystavuje.
 *
 * Jeden souhlas fakturu vystaví a pošle zákazníkovi (#277): zprávu s odkazem do portálu zařadí
 * {@see IssuedDocumentMessage::send()} v téže transakci kanálem z karty. Text karty kanál říká („… a poslat ji zákazníkovi SMS?“), bez kanálu proč
 * neodejde (zákaz kontaktu, žádný kontakt; `preview.unsent`); věta souhlasu řekne, kudy odkaz odchází, nebo proč
 * neodešel, podle výsledku uloženého při odeslání ({@see self::outcomeNote()}). Faktura je neměnný doklad: neodeslaná
 * zpráva vystavení nevrací (zakladatel 4. 12. 2026: doklad a platby jsou dvě odpovědnosti). Podpis v noci fakturu vystaví
 * hned a zpráva počká na ráno ({@see MorningSend::holdsFollowUp()}); doklad ani datum vystavení se tím nemění.
 */
final readonly class IssueInvoiceCommand implements ActsUnderAgreement, ComposesFacts, ExplainsMissingAggregate, GrantedByAgreement, InformsCustomer, IssuesDocument, LabelsKind, PayloadForModel, ReportsUnseen
{
    use IssuesDraftInPlace;

    public const string NAME = 'issue_invoice';

    /** Text karty s kanálem, kterým faktura po vystavení odejde (slovo kanálu z modulu kanálu). */
    private const string TEXT = 'Vystavit fakturu na %s (%s) a poslat ji zákazníkovi %s?';

    /** Text karty, když zákazník nemá kanál, kterým mu jde psát: faktura se jen vystaví. */
    private const string TEXT_UNSENT = 'Vystavit fakturu na %s (%s)? Zákazníkovi ji nemám kudy poslat.';

    /** Text karty, když zákazník řekl „nepište mi“: faktura se jen vystaví. */
    private const string TEXT_REFUSED = 'Vystavit fakturu na %s (%s)? Zákazník řekl, ať mu nepíšeme, takže ji jen vystavím.';

    /** Text karty bez kanálu podle kódu `preview.unsent`; jiný kód je {@see self::TEXT_UNSENT}. */
    private const array TEXTS_UNSENT = [
        PortalMessageOutcome::CUSTOMER_REFUSED => self::TEXT_REFUSED,
        PortalMessageOutcome::UNREACHABLE => 'Vystavit fakturu na %s (%s)? Zákazníkovi ji teď'.PortalLinkSharing::CANNOT_SEND,
    ];

    /** Odběratel v textu karty u zákazníka bez jména; vystavení brání důvod `buyer_name_missing`. */
    private const string NAMELESS = 'zákazník bez jména';

    private const string OUTCOME = 'Faktura %s (%s) je vystavená na %s se splatností %s.';

    /** Zpráva je zařazená, ne nutně doručená: „odchází“ (review #1802). */
    private const string SENT = ' Odkaz na ni odchází zákazníkovi %s.';

    /** Zpráva podepsaná v noci čeká na ráno (zakladatel 9. 12. 2026: „Ano, takhle (Doporučeno)“): kanál a kdy odejde. */
    private const string HELD = ' Odkaz na ni odejde zákazníkovi %s %s.';

    /** Proč zpráva s fakturou neodešla, podle kódu {@see PortalMessageOutcome}; jiný kód je {@see self::FAILED}. */
    private const array UNSENT = [
        PortalMessageOutcome::CUSTOMER_REFUSED => ' Zákazníkovi neodešla: řekl, ať mu nepíšeme.',
        PortalMessageOutcome::NO_CONTACT => ' Zákazníkovi neodešla: nemá kontakt, kudy mu ji poslat.',
        PortalMessageOutcome::UNREACHABLE => ' Zákazníkovi neodešla'.PortalLinkSharing::NOT_SENT,
        RefuseOutbound::UNREACHABLE_CHANNEL => ' Zákazníkovi neodešla: kanálem z karty mu ji teď doručit nejde.',
        PortalMessageOutcome::REACHABLE_SINCE_CARD => ' Zákazníkovi neodešla: když karta vznikla, nebylo kudy mu ji poslat. Teď už mu psát jde.',
        // Zákaz domluvený mezi souhlasem dohodou a odesláním ({@see SendingAgreements}).
        ClaimMessage::AGREEMENT_FORBIDS => ' Zákazníkovi neodešla: máme domluvené, že mu z vlastní iniciativy nepíšu.',
        // Zpráva čekající na ráno se mezitím vrátila nebo stáhla (review #1865 S1); neodeslaná (`failed`) je {@see self::FAILED}.
        OutboundStatus::Undone->value => ' Odkaz na ni zákazníkovi neodešel: zpráva byla před odesláním vrácena.',
        OutboundStatus::Withdrawn->value => ' Odkaz na ni zákazníkovi neodešel: zpráva byla před odesláním stažena.',
    ];

    /**
     * Upozornění karty, kterou vyřídila dohoda, o už vystavené faktuře: ta se nemění, doplnění platí až pro další.
     * TODO(#746): text pro model bez evalu.
     */
    public const string NO_REGISTRY_ENTRY = 'Chybí na ní údaj o zápisu v rejstříku; platí i tak, pro další faktury ho jde doplnit v údajích firmy.';

    private const string FAILED = ' Zákazníkovi neodešla, poslat ji nešlo.';

    private const string CODE = 'invalid_payload';

    /** Koncept mezitím zmizel (zahozený); věta stejná jako v ověření karty. */
    private const string DRAFT_GONE = 'Koncept faktury neexistuje.';

    public function __construct(private Actions $actions, private ProposalSubjects $subjects, private Channels $channels, private IssuedDocumentMessage $message) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'vystavení faktury';
    }

    /**
     * „Vystavit fakturu na 9 200 Kč (Jan Novák) a poslat ji zákazníkovi SMS?“ Částka, odběratel a kanál ze vstupu, který
     * ověří {@see validate()}; vstup bez kanálu řekne, proč faktura neodejde (`preview.unsent`). Neznámý kanál text nemá.
     */
    public function text(array $input): ?string
    {
        $payable = $input['payable'] ?? null;
        if (! is_int($payable)) {
            return null;
        }
        $buyer = data_get($input, 'preview.buyer.name');
        $wording = new PortalMessageWording(self::TEXT, self::TEXTS_UNSENT, self::TEXT_UNSENT);

        return $wording->phrase($this->channels, $input['channel'] ?? null, data_get($input, 'preview.unsent'), SpokenAmount::of($payable), is_string($buyer) ? $buyer : self::NAMELESS);
    }

    /**
     * Položky a součty konceptu, ze kterých je text karty složený (`preview` a `payable`, snímek z doby vzniku karty;
     * #1717 B1'), částky stejně jako text karty.
     */
    public function composedFacts(array $input): array
    {
        return is_array($input['preview'] ?? null) ? SpokenCardPreview::facts(['payable' => $input['payable'] ?? null, ...$input['preview']]) : [];
    }

    /**
     * „Faktura 2026000001 (Jan Novák) je vystavená na 9 200 Kč se splatností 10. prosince. Odkaz na ni odchází
     * zákazníkovi SMS.“ Číslo, částka a splatnost z vystaveného dokladu, kanál ze zprávy zařazené při vystavení; když
     * zpráva není, důvod uložený při odeslání ({@see PortalMessages::outcome()}), ne dnešní stav zákazníka. Zpráva, která
     * se vrátila nebo stáhla dřív, než odešla, je neodeslaná se svým stavem (věta se čte živě).
     */
    public function outcomeNote(Result $result): ?string
    {
        $invoice = self::issuedInvoice($result);
        $buyer = $invoice?->buyer_snapshot['name'] ?? null;
        if ($invoice === null || ! is_string($buyer)) {
            return null;
        }
        $payment = IssuedPayment::of($invoice);
        $issued = sprintf(self::OUTCOME, $payment->documentNumber, $buyer, SpokenAmount::of($payment->payable, $payment->currency), SpokenTime::date($payment->dueDate));

        return $issued.$this->message->note($invoice, new PortalMessageWording(self::SENT, self::UNSENT, self::FAILED, self::HELD));
    }

    /** Údaj, který na vystavené faktuře chybí (`supplier_snapshot`), ne ten, který chyběl na kartě. */
    public function unseenNote(Result $result): ?string
    {
        $invoice = self::issuedInvoice($result);

        return $invoice !== null && ($invoice->supplier_snapshot['registry_entry'] ?? null) === null ? self::NO_REGISTRY_ENTRY : null;
    }

    /** Faktura, kterou provedení s výsledkem `$result` vystavilo; `null`, když žádnou. */
    private static function issuedInvoice(Result $result): ?Document
    {
        $id = $result->data['document_id'] ?? null;
        $invoice = is_string($id) ? Document::query()->find($id) : null;

        return $invoice?->state === Document::ISSUED ? $invoice : null;
    }

    /** Částka k úhradě a náhled faktury v korunách ({@see SpokenCardPreview::forModel()}). */
    public function payloadForModel(array $payload): array
    {
        return SpokenAmount::fields([...$payload, 'preview' => SpokenCardPreview::forModel($payload['preview'] ?? null)], ['payable']);
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, InvoiceCardInput::FIELDS, [], self::CODE);
        $version = PayloadFields::count($input, 'expected_version', self::CODE);
        $method = PaymentMethod::tryFrom(PayloadFields::text($input, 'payment_method', self::CODE)) ?? throw new Rejection(self::CODE, 'Neznámý způsob platby.');
        $dueDays = is_int($input['due_days']) ? $input['due_days'] : throw new Rejection(self::CODE, 'Pole due_days musí být celé číslo.');
        $account = PayloadFields::id($input, 'bank_account_id', self::CODE, nullable: true);
        $channel = $input['channel'];
        if ($channel !== null && (! is_string($channel) || $this->channels->find($channel) === null)) {
            throw new Rejection(self::CODE, 'Neznámý kanál odeslání.');
        }

        $draft = InvoiceCardInput::draft($input['document_id']);
        if ($draft->version !== $version) {
            throw new Rejection('stale_version', 'Koncept faktury se mezitím změnil.');
        }
        $customer = $this->subjects->get($subject->type)->customerId($subject->id);
        if ($customer !== null && strtolower($customer) !== strtolower(DocumentCustomer::of($draft))) {
            throw new Rejection(self::CODE, 'Faktura nepatří zákazníkovi, u kterého karta vzniká.');
        }
        self::assertCurrent($input, InvoiceCardInput::of($draft, $method, $dueDays, $account, $channel));
    }

    public function requiresSignature(): bool
    {
        return true;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function grantedActions(array $input): array
    {
        return [IssueDocument::ofCard($input)];
    }

    /** Zpráva s fakturou; karta bez kanálu nic neposílá. */
    public function messageWindows(array $input): array
    {
        /** @var array{document_id: string, channel: string|null} $input ověřený vstup */
        return $input['channel'] === null ? [] : [$this->message->window(AggregateLookup::find(Document::class, $input['document_id']))];
    }

    /** Faktura nemluví o žádném čase, který by čekáním zmeškala. */
    public function mustKnowBy(array $input): array
    {
        return [];
    }

    /** Vystavení a s kanálem na kartě i odeslání: fakturu drží dohoda o kterémkoli z nich ({@see SendingAgreements::forbids()}). */
    public function acts(array $input, Proposal $proposal): ?array
    {
        $issue = IssueDocument::ofCard($input);
        $act = app(TypeAuthorization::class)->actOf($issue);

        return $act === null ? null : [$act, ...(($input['channel'] ?? null) === null ? [] : [SendingAgreements::act(AggregateLookup::find(Document::class, $issue->documentId))])];
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        $action = IssueDocument::fromApproved($command);
        $issued = $this->actions->run(self::issuer($actor, $command, $action), $action, $command->idempotencyKey, $command->signature);

        return $issued->ok() ? $this->message->send($issued, $actor, $command) : $issued;
    }

    /**
     * Kdo fakturu vystaví: po podpisu řemeslník, po souhlasu dohodou parťák za něj pod stropem povolení. `Actions::run`
     * pod ním dohodu ověří znovu, takže odvolaná mezi souhlasem a vystavením už fakturu nevystaví.
     */
    private static function issuer(Actor $tradesman, ApprovedCommand $command, IssueDocument $action): Actor
    {
        return Answer::byAgreement($command->answer)
            ? Actor::assistantFor($command->companyId, $command->approvedBy)->under(VerdictCeiling::gate(Verdict::ExecuteAndNotify, $action->customerId(), true))
            : $tradesman;
    }

    public function missingAggregate(RejectedMissingAggregate $missing, array $input): ?Rejection
    {
        $draft = $input['document_id'] ?? null;

        return is_string($draft) && $missing->concerns(Document::class, $draft) ? new Rejection(self::CODE, self::DRAFT_GONE) : null;
    }

    /**
     * Vstup karty je náhled, jaký koncept dává teď: jiná částka je `total_changed`, jiný náhled při stejné částce
     * `preview_changed` (stejné kódy jako u vystavení).
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $current
     *
     * @throws Rejection
     */
    private static function assertCurrent(array $input, array $current): void
    {
        if ($input['payable'] !== $current['payable']) {
            throw new Rejection('total_changed', 'Částka k úhradě na kartě nesedí s konceptem.', ['payable' => $current['payable']]);
        }
        if (CanonicalJson::encode($input) !== CanonicalJson::encode($current)) {
            throw new Rejection('preview_changed', 'Náhled na kartě nesedí s konceptem.');
        }
    }
}
