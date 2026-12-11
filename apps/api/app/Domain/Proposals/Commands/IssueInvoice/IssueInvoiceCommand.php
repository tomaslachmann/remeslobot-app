<?php

namespace App\Domain\Proposals\Commands\IssueInvoice;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\RejectedMissingAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Messages\PortalMessageOutcome;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Document;
use App\Domain\Documents\Messages\InvoiceClaim;
use App\Domain\Documents\Messages\Issued\InvoiceIssuedTemplate;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\ExplainsMissingAggregate;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Outbound\Morning\MorningSend;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\RefuseOutbound;
use App\Support\Json\CanonicalJson;
use App\Support\Tenancy\CompanyContext;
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
 * Podpis vždy (`requiresSignature`): oblast peníze žádná akce nedeklaruje, takže ji dohoda o samostatnosti
 * (`Rules/Kinds/Autonomy/AutonomyRules.php`, #1446) nepovolí.
 * TODO(#58): s povolením oblasti peníze rozhodnout, jestli ho `IssueDocument` (`GrantReplacesSignature`) nahradí i tady.
 * Má-li subjekt návrhu zákazníka (místnost, zakázka), koncept musí být jeho zakázky. Zákazník doklady nevystavuje.
 *
 * Jeden souhlas fakturu vystaví a pošle zákazníkovi (#277): zprávu s odkazem do portálu zařadí {@see self::handOver()}
 * v téže transakci kanálem z karty. Text karty kanál říká („… a poslat ji zákazníkovi SMS?“), bez kanálu proč
 * neodejde (zákaz kontaktu, žádný kontakt; `preview.unsent`); věta souhlasu řekne, kudy odkaz odchází, nebo proč
 * neodešel, podle výsledku uloženého při odeslání ({@see self::outcomeNote()}). Faktura je neměnný doklad: neodeslaná
 * zpráva vystavení nevrací (zakladatel 4. 12. 2026: doklad a platby jsou dvě odpovědnosti). Podpis v noci fakturu vystaví
 * hned a zpráva počká na ráno ({@see MorningSend::holdsFollowUp()}); doklad ani datum vystavení se tím nemění.
 */
final readonly class IssueInvoiceCommand implements ComposesText, ExplainsMissingAggregate, LabelsKind, ReportsOutcome
{
    public const string NAME = 'issue_invoice';

    /** Text karty s kanálem, kterým faktura po vystavení odejde (slovo kanálu z modulu kanálu). */
    private const string TEXT = 'Vystavit fakturu na %s (%s) a poslat ji zákazníkovi %s?';

    /** Text karty, když zákazník nemá kanál, kterým mu jde psát: faktura se jen vystaví. */
    private const string TEXT_UNSENT = 'Vystavit fakturu na %s (%s)? Zákazníkovi ji nemám kudy poslat.';

    /** Text karty, když zákazník řekl „nepište mi“: faktura se jen vystaví. */
    private const string TEXT_REFUSED = 'Vystavit fakturu na %s (%s)? Zákazník řekl, ať mu nepíšeme, takže ji jen vystavím.';

    /** Text karty u faktury bez zakázky: odkaz na člověka zatím není, faktura se jen vystaví. TODO(#1881). */
    private const string TEXT_WITHOUT_JOB = 'Vystavit fakturu na %s (%s)? Fakturu bez zakázky zákazníkovi zatím poslat neumím, takže ji jen vystavím.';

    /** Text karty bez kanálu podle kódu `preview.unsent`; jiný kód je {@see self::TEXT_UNSENT}. */
    private const array TEXTS_UNSENT = [
        PortalMessageOutcome::CUSTOMER_REFUSED => self::TEXT_REFUSED,
        PortalMessageOutcome::WITHOUT_JOB => self::TEXT_WITHOUT_JOB,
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
        RefuseOutbound::UNREACHABLE_CHANNEL => ' Zákazníkovi neodešla: kanálem z karty mu ji teď doručit nejde.',
        // Zpráva čekající na ráno se mezitím vrátila nebo stáhla (review #1865 S1); neodeslaná (`failed`) je {@see self::FAILED}.
        OutboundStatus::Undone->value => ' Odkaz na ni zákazníkovi neodešel: zpráva byla před odesláním vrácena.',
        OutboundStatus::Withdrawn->value => ' Odkaz na ni zákazníkovi neodešel: zpráva byla před odesláním stažena.',
        // TODO(#1881): faktura bez zakázky zprávu zatím nemá.
        PortalMessageOutcome::WITHOUT_JOB => ' Zákazníkovi neodešla: fakturu bez zakázky zatím posílat neumím.',
    ];

    private const string FAILED = ' Zákazníkovi neodešla, poslat ji nešlo.';

    private const string CODE = 'invalid_payload';

    /** Koncept mezitím zmizel (zahozený); věta stejná jako v ověření karty. */
    private const string DRAFT_GONE = 'Koncept faktury neexistuje.';

    public function __construct(private Actions $actions, private ProposalSubjects $subjects, private Channels $channels, private PortalMessages $messages) {}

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
        $channel = $input['channel'] ?? null;
        $module = is_string($channel) ? $this->channels->find($channel) : null;
        if (! is_int($payable) || ($channel !== null && $module === null)) {
            return null;
        }
        $buyer = data_get($input, 'preview.buyer.name');
        $buyer = is_string($buyer) ? $buyer : self::NAMELESS;
        if ($module !== null) {
            return sprintf(self::TEXT, SpokenAmount::of($payable), $buyer, $module->viaWords());
        }

        $unsent = data_get($input, 'preview.unsent');

        return sprintf(is_string($unsent) ? self::TEXTS_UNSENT[$unsent] ?? self::TEXT_UNSENT : self::TEXT_UNSENT, SpokenAmount::of($payable), $buyer);
    }

    /**
     * „Faktura 2026000001 (Jan Novák) je vystavená na 9 200 Kč se splatností 10. prosince. Odkaz na ni odchází
     * zákazníkovi SMS.“ Číslo, částka a splatnost z vystaveného dokladu, kanál ze zprávy zařazené při vystavení; když
     * zpráva není, důvod uložený při odeslání ({@see PortalMessages::outcome()}), ne dnešní stav zákazníka. Zpráva, která
     * se vrátila nebo stáhla dřív, než odešla, je neodeslaná se svým stavem (věta se čte živě).
     */
    public function outcomeNote(Result $result): ?string
    {
        $id = $result->data['document_id'] ?? null;
        $invoice = is_string($id) ? Document::query()->find($id) : null;
        $buyer = $invoice?->buyer_snapshot['name'] ?? null;
        if ($invoice === null || $invoice->state !== Document::ISSUED || ! is_string($buyer)) {
            return null;
        }
        $payment = IssuedPayment::of($invoice);
        $issued = sprintf(self::OUTCOME, $payment->documentNumber, $buyer, SpokenAmount::of($payment->payable, $payment->currency), SpokenTime::date($payment->dueDate));
        $message = $this->messages->outcome($invoice->company_id, self::messageKey($invoice->id));
        if ($message === null) {
            // Faktura bez zakázky zprávu nemá (TODO(#1881)): Bára řekne po pravdě, že zákazníkovi neodešla.
            return $issued.($invoice->job_id === null ? self::UNSENT[PortalMessageOutcome::WITHOUT_JOB] : '');
        }
        if ($message->channel !== null) {
            $via = $this->channels->get($message->channel)->viaWords();

            return $issued.($message->heldUntil === null ? sprintf(self::SENT, $via) : sprintf(self::HELD, $via, SpokenTime::on($message->heldUntil, Company::query()->findOrFail($invoice->company_id)->timezone)));
        }

        return $issued.(self::UNSENT[$message->code ?? ''] ?? self::FAILED);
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

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        $issued = $this->actions->run($actor, IssueDocument::fromApproved($command), $command->idempotencyKey, $command->signature);

        return $issued->ok() ? $this->handOver($issued, $actor, $command) : $issued;
    }

    public function missingAggregate(RejectedMissingAggregate $missing, array $input): ?Rejection
    {
        $draft = $input['document_id'] ?? null;

        return is_string($draft) && $missing->concerns(Document::class, $draft) ? new Rejection(self::CODE, self::DRAFT_GONE) : null;
    }

    /**
     * Vystavenou fakturu pošle zákazníkovi kanálem z karty (`$command->input['channel']`) šablonou s tvrzením `invoice`
     * z dokladu a odkazem do portálu ({@see PortalMessages}), v téže transakci exekutoru jako vystavení; karta bez kanálu
     * nic neposílá, jen se zapíše proč. Výsledek vystavení vrací vždy: odeslání běží v uloženém bodě, takže odmítnutí
     * ani chyba (i při skládání tvrzení) vystavení nevrátí; věta souhlasu řekne, jak odeslání dopadlo. Opakované
     * provedení zprávu podruhé nezařadí (klíč zprávy je z dokladu, {@see self::messageKey()}).
     */
    private function handOver(Result $issued, Actor $actor, ApprovedCommand $command): Result
    {
        $channel = $command->input['channel'] ?? null;
        $id = $issued->data['document_id'] ?? null;
        $job = is_string($id) ? CompanyContext::run($command->companyId, fn () => Document::query()->whereKey($id)->value('job_id')) : null;
        // TODO(#1881): doklad na člověka nemá zakázku, zprávu zákazníkovi zatím neposíláme (a nezapisujeme proč).
        if (is_string($id) && is_string($job)) {
            $claims = fn (): array => [InvoiceClaim::of(IssuedPayment::of(Document::query()->findOrFail($id)))];
            $this->messages->send($actor, $job, InvoiceIssuedTemplate::NAME, self::messageKey($id), is_string($channel) ? $channel : null, $claims, followUp: true);
        }

        return $issued;
    }

    /** Klíč zprávy zákazníkovi s vystavenou fakturou `$documentId`: jedna zpráva na vystavení. */
    private static function messageKey(string $documentId): string
    {
        return "invoice:{$documentId}:issued_message";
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
