<?php

namespace App\Domain\Proposals\Commands\IssueInvoice;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Channels\Channels;
use App\Support\Json\CanonicalJson;
use App\Support\Time\SpokenTime;

/**
 * Karta „Vystavit a poslat“ (#1160, story #51; zakladatel 25. 11. 2026: „Vystavit a poslat (Doporučeno)“): koncept
 * faktury řemeslník schválí podpisem zařízení a {@see IssueDocument} ho za něj vystaví. Vstup je koncept a jeho verze,
 * částka k úhradě a otisk náhledu, způsob platby, lhůta, účet, kanál a náhled pro kartu ({@see InvoiceCardInput}),
 * tedy totéž, co podepisuje přímé vystavení. Karta s jiným náhledem, než jaký koncept dnes dává, nevznikne
 * (`total_changed`, `preview_changed`); text karty skládá ze vstupu ({@see ComposesText}).
 *
 * Karta vznikne i nad konceptem, který se zatím nevystaví: položka s odhadnutou sazbou (`document_incomplete`, Bára
 * se doptá, #1485) nebo chybějící fakturační údaje (`RequiredDetails`). Odmítnutí po souhlasu se vrátí Báře důvodem
 * ve větě souhlasu (`ApprovalWords`, „Schváleno, ale nešlo to: …“) a ta se doptá stávajícími nástroji
 * (`propose_billing_details`, `propose_company_details`); koncept zůstane a nová karta ho nabídne znovu.
 *
 * Podpis vždy (`requiresSignature`): povolení oblastí neexistují (`Actions/Internal/NoAreaPermissions.php`).
 * TODO(#58): s povolením oblasti peníze rozhodnout, jestli ho `IssueDocument` (`GrantReplacesSignature`) nahradí i tady.
 * Má-li subjekt návrhu zákazníka (místnost, zakázka), koncept musí být jeho zakázky. Zákazník doklady nevystavuje.
 *
 * Jeden souhlas fakturu vystaví a předá k odeslání ({@see self::handOver()}). TODO(#277): odeslání samo (šablona
 * faktury, kanál z karty, věta „kudy odešla“); do té doby věta souhlasu řekne, že zákazníkovi nic neodešlo.
 */
final readonly class IssueInvoiceCommand implements ComposesText, LabelsKind, ReportsOutcome
{
    public const string NAME = 'issue_invoice';

    /** TODO(#277): text karty řekne i kanál („… a poslat SMS?“), až odeslání bude. */
    private const string TEXT = 'Vystavit fakturu na %s (%s)?';

    /** TODO(#277): s odesláním říct, kudy faktura zákazníkovi odešla. */
    private const string OUTCOME = 'Faktura %s (%s) je vystavená na %s se splatností %s. Zákazníkovi zatím nic neodešlo.';

    /** Upozornění z #1454: údaj o zápisu v rejstříku (§ 435 OZ) firma nemá, doklad se vystaví i bez něj. */
    private const string NO_REGISTRY_ENTRY = ' Na faktuře chybí údaj o zápisu v rejstříku; faktura platí i tak, ale řekni řemeslníkovi, ať ho doplní v údajích firmy.';

    private const string CODE = 'invalid_payload';

    public function __construct(private Actions $actions, private ProposalSubjects $subjects, private Channels $channels) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'vystavení faktury';
    }

    /** „Vystavit fakturu na 9 200 Kč (Jan Novák)?“ Částka i odběratel ze vstupu, který ověří {@see validate()}. */
    public function text(array $input): ?string
    {
        $payable = $input['payable'] ?? null;
        $buyer = data_get($input, 'preview.buyer');

        return is_int($payable) && is_string($buyer) ? sprintf(self::TEXT, SpokenAmount::of($payable), $buyer) : null;
    }

    /**
     * „Faktura 2026000001 (Jan Novák) je vystavená na 9 200 Kč se splatností 10. prosince. Zákazníkovi zatím nic
     * neodešlo.“ Číslo, částka a splatnost z vystaveného dokladu; bez údaje o zápisu v rejstříku i upozornění.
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
        $note = sprintf(self::OUTCOME, $payment->documentNumber, $buyer, SpokenAmount::of($payment->payable, $payment->currency), SpokenTime::date($payment->dueDate));

        return ($invoice->supplier_snapshot['registry_entry'] ?? null) === null ? $note.self::NO_REGISTRY_ENTRY : $note;
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, InvoiceCardInput::FIELDS, [], self::CODE);
        $id = (string) PayloadFields::id($input, 'document_id', self::CODE);
        $version = PayloadFields::count($input, 'expected_version', self::CODE);
        $method = PaymentMethod::tryFrom(PayloadFields::text($input, 'payment_method', self::CODE)) ?? throw new Rejection(self::CODE, 'Neznámý způsob platby.');
        $dueDays = is_int($input['due_days']) ? $input['due_days'] : throw new Rejection(self::CODE, 'Pole due_days musí být celé číslo.');
        $account = PayloadFields::id($input, 'bank_account_id', self::CODE, nullable: true);
        $channel = $input['channel'];
        if ($channel !== null && (! is_string($channel) || $this->channels->find($channel) === null)) {
            throw new Rejection(self::CODE, 'Neznámý kanál odeslání.');
        }

        $draft = Document::query()->find($id) ?? throw new Rejection(self::CODE, 'Koncept faktury neexistuje.');
        if ($draft->doc_type !== InvoiceType::NAME) {
            throw new Rejection(self::CODE, 'Karta vystaví jen fakturu.');
        }
        if ($draft->state !== Document::DRAFT) {
            throw new Rejection('document_already_issued', 'Doklad už je vystavený.');
        }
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

        return $issued->ok() ? $this->handOver($issued, $command) : $issued;
    }

    /**
     * Místo, kde se vystavená faktura předává k odeslání zákazníkovi kanálem z karty (`$command->input['channel']`).
     * TODO(#277): zařadit zprávu s fakturou (šablona, odkaz do portálu) v téže transakci exekutoru; do té doby nic
     * neodchází a věta souhlasu to říká ({@see outcomeNote()}).
     */
    private function handOver(Result $issued, ApprovedCommand $command): Result
    {
        return $issued;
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
