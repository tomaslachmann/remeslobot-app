<?php

namespace App\Domain\Proposals\Commands\IssueInvoice;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Document;
use App\Domain\Documents\Messages\InvoiceClaim;
use App\Domain\Documents\Messages\Issued\InvoiceIssuedTemplate;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Channels\Channels;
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
 * Podpis vždy (`requiresSignature`): povolení oblastí neexistují (`Actions/Internal/NoAreaPermissions.php`).
 * TODO(#58): s povolením oblasti peníze rozhodnout, jestli ho `IssueDocument` (`GrantReplacesSignature`) nahradí i tady.
 * Má-li subjekt návrhu zákazníka (místnost, zakázka), koncept musí být jeho zakázky. Zákazník doklady nevystavuje.
 *
 * Jeden souhlas fakturu vystaví a pošle zákazníkovi (#277): zprávu s odkazem do portálu zařadí {@see self::handOver()}
 * v téže transakci kanálem z karty. Text karty kanál říká („… a poslat ji zákazníkovi SMS?“), věta souhlasu řekne,
 * kudy odkaz odešel, nebo proč neodešel ({@see self::outcomeNote()}). Faktura je neměnný doklad: neodeslaná zpráva
 * vystavení nevrací (zakladatel 4. 12. 2026: doklad a platby jsou dvě odpovědnosti).
 */
final readonly class IssueInvoiceCommand implements ComposesText, LabelsKind, ReportsOutcome
{
    public const string NAME = 'issue_invoice';

    /** Text karty s kanálem, kterým faktura po vystavení odejde (slovo kanálu z {@see PortalMessages::via()}). */
    private const string TEXT = 'Vystavit fakturu na %s (%s) a poslat ji zákazníkovi %s?';

    /** Text karty, když zákazník nemá kanál, kterým mu jde psát: faktura se jen vystaví. */
    private const string TEXT_UNSENT = 'Vystavit fakturu na %s (%s)? Zákazníkovi ji nemám kudy poslat.';

    /** Odběratel v textu karty u zákazníka bez jména; vystavení brání důvod `buyer_name_missing`. */
    private const string NAMELESS = 'zákazník bez jména';

    private const string OUTCOME = 'Faktura %s (%s) je vystavená na %s se splatností %s.';

    private const string SENT = ' Odkaz na ni odešel zákazníkovi %s.';

    private const string REFUSED = ' Zákazníkovi neodešla: řekl, ať mu nepíšeme.';

    private const string NOWHERE = ' Zákazníkovi neodešla: nemá kontakt, kudy mu ji poslat.';

    private const string CODE = 'invalid_payload';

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
     * ověří {@see validate()}; vstup bez kanálu řekne, že faktura neodejde. Neznámý kanál text nemá.
     */
    public function text(array $input): ?string
    {
        $payable = $input['payable'] ?? null;
        $channel = $input['channel'] ?? null;
        if (! is_int($payable) || ($channel !== null && (! is_string($channel) || $this->channels->find($channel) === null))) {
            return null;
        }
        $buyer = data_get($input, 'preview.buyer.name');
        $buyer = is_string($buyer) ? $buyer : self::NAMELESS;

        return $channel === null ? sprintf(self::TEXT_UNSENT, SpokenAmount::of($payable), $buyer) : sprintf(self::TEXT, SpokenAmount::of($payable), $buyer, PortalMessages::via($channel));
    }

    /**
     * „Faktura 2026000001 (Jan Novák) je vystavená na 9 200 Kč se splatností 10. prosince. Odkaz na ni odešel zákazníkovi
     * SMS.“ Číslo, částka a splatnost z vystaveného dokladu, kanál ze zprávy zařazené při vystavení; když zpráva není,
     * proč: zákazník řekl „nepište mi“, nebo nemá kanál, kterým mu jde psát (Bára se pak doptá na kontakt).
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
        $channel = $this->messages->sentVia(self::messageKey($invoice->id));
        if ($channel !== null) {
            return $issued.sprintf(self::SENT, PortalMessages::via($channel));
        }

        return $issued.($this->messages->refused($invoice->job_id) ? self::REFUSED : self::NOWHERE);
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
        if ($customer !== null && strtolower($customer) !== strtolower(JobCustomer::of($draft->job_id))) {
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

    /**
     * Vystavenou fakturu pošle zákazníkovi kanálem z karty (`$command->input['channel']`) šablonou s tvrzením `invoice`
     * z dokladu a odkazem do portálu ({@see PortalMessages}), v téže transakci exekutoru jako vystavení. Karta bez kanálu
     * nic neposílá. Výsledek vystavení vrací vždy: zpráva, která neodešla, vystavení nevrací a věta souhlasu řekne proč.
     * Opakované provedení zprávu podruhé nezařadí (klíč zprávy je z dokladu, {@see self::messageKey()}).
     */
    private function handOver(Result $issued, Actor $actor, ApprovedCommand $command): Result
    {
        $channel = $command->input['channel'] ?? null;
        $id = $issued->data['document_id'] ?? null;
        if (is_string($channel) && is_string($id)) {
            CompanyContext::run($command->companyId, function () use ($actor, $channel, $id): void {
                $invoice = Document::query()->findOrFail($id);
                $this->messages->send($actor, $invoice->job_id, InvoiceIssuedTemplate::NAME, self::messageKey($id), $channel, InvoiceClaim::of(IssuedPayment::of($invoice)));
            });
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
