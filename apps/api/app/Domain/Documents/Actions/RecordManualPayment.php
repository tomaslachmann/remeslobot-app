<?php

namespace App\Domain\Documents\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Events\PaymentRecorded;
use App\Domain\Jobs\JobCustomer;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Řemeslník řekl, že dostal zaplaceno (CONTEXT: Platba; ADR 0004, #52): vznikne platba se zdrojem „ručně“,
 * původem (kdo a kdy to řekl) a alokací na vystavený doklad. Bez částky platí celý zbytek k úhradě („Novák
 * zaplatil“), s částkou jen tolik (částečná platba). Víc, než zbývá, se odmítne se zbytkem v datech a Bára se
 * zeptá zpět; přeplatek se před pilotem neeviduje a platba vždy patří k dokladu (zakladatel 23. 11. 2026, #52).
 * Stav úhrady se nikam nepíše, odvodí se z alokací ({@see DocumentBilling}).
 *
 * Třída rizika „na potvrzení, dokud řemeslník oblast nepovolí“ jako ostatní potvrzení plateb, bez podpisu
 * zařízení (zakladatel 23. 11. 2026: „Ne, stačí potvrzení“); zákazník platbu nezapíše nikdy. Finance vidí a mění
 * jen vlastník (zakladatel 9. 11. 2026: „Finance jen majitel“), proto akci provede jen vlastník, sám nebo parťák
 * za něj. TODO(#596): člen s právem na peníze, až budou role.
 *
 * TODO(#52): zakladatel rozhodl „na potvrzení, dokud řemeslník oblast nepovolí“ (`ConfirmUntilGranted`). Dokud
 * není storno platby (část C), nese akce `AlwaysConfirm` (rozhodnutí orchestrátora, review #1415 S1): povolení
 * oblasti peníze (#58) by jinak zápis zautomatizovalo a omyl by nešel vrátit. Část C třídu vrátí.
 * TODO(#52): s návratem `ConfirmUntilGranted` vrátit i test zápisu s povolením a jeho idempotence (cesta `run()`
 * v `RecordPaymentTool`), který teď v `RecordPaymentToolTest` čeká kartu.
 */
final readonly class RecordManualPayment implements Action, AlwaysConfirm, ConcernsCustomer, CustomerNever
{
    /**
     * @param  int|null  $amount  zaplaceno v haléřích; `null` = celý zbytek k úhradě
     * @param  string|null  $toldAt  kdy to řemeslník řekl (ISO 8601 s pásmem); `null` = teď
     */
    public function __construct(
        public string $documentId,
        public ?int $amount = null,
        public ?string $toldAt = null,
    ) {}

    public function customerId(): string
    {
        return JobCustomer::of(AggregateLookup::find(Document::class, $this->documentId)->job_id);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if (! CompanyRoles::ownerActs($context->actor)) {
            throw new Rejection('money_owner_only', 'Platby zapisuje jen vlastník firmy.');
        }
        $toldAt = $this->toldAt();
        $document = LockedAggregate::find(Document::class, $this->documentId);
        $amount = self::allocatable($document, $this->amount);

        $paymentId = (string) Str::uuid7();
        $company = Company::current();
        $now = now();
        DB::table('payments')->insert([
            'id' => $paymentId,
            'company_id' => $company->id,
            'source' => 'manual',
            'amount' => $amount,
            'currency' => 'CZK',
            'paid_on' => (string) $company->timezone->localDate($toldAt),
            'told_by' => $context->actor->id,
            'told_at' => $toldAt,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('payment_allocations')->insert([
            'id' => (string) Str::uuid7(),
            'company_id' => $company->id,
            'payment_id' => $paymentId,
            'document_id' => $document->id,
            'amount' => $amount,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $context->record(PaymentRecorded::class, $paymentId, ['job_id' => $document->job_id, 'document_id' => $document->id, 'source' => 'manual']);

        return [
            'payment_id' => $paymentId,
            'outstanding' => DocumentBilling::outstanding($document),
            'billing_state' => DocumentBilling::state($document, $company->today())->value,
        ];
    }

    /**
     * Kolik jde na doklad zapsat: `$amount`, nebo bez něj celý zbytek k úhradě. Jediné místo těch pravidel pro akci
     * i pro kartu návrhu (`RecordPaymentCommand`), ať karta nečeká na platbu, kterou akce odmítne.
     *
     * @throws Rejection `document_not_issued`, `nothing_to_pay`, `invalid_payment_amount`, `allocation_exceeds_document` (se zbytkem v datech)
     */
    public static function allocatable(Document $document, ?int $amount): int
    {
        if ($document->state !== Document::ISSUED) {
            throw new Rejection('document_not_issued', 'Platbu jde přiřadit jen k vystavenému dokladu.');
        }
        $outstanding = DocumentBilling::outstanding($document);
        if ($outstanding <= 0) {
            throw new Rejection('nothing_to_pay', 'Na dokladu už nic k úhradě nezbývá.');
        }
        $amount ??= $outstanding;
        if ($amount <= 0) {
            throw new Rejection('invalid_payment_amount', 'Zaplacená částka musí být kladná.');
        }
        if ($amount > $outstanding) {
            throw new Rejection('allocation_exceeds_document', 'Platba je vyšší, než kolik na dokladu zbývá zaplatit.', ['outstanding' => $outstanding]);
        }

        return $amount;
    }

    /**
     * Okamžik, kdy to řemeslník řekl, v UTC: sezení databáze je v UTC a vazba data posun pásma nepřenese, takže
     * uložený i kontrolovaný okamžik je tentýž.
     *
     * @throws Rejection čas není ISO 8601 s pásmem nebo je v budoucnu
     */
    private function toldAt(): CarbonImmutable
    {
        $now = CarbonImmutable::instance(now())->utc();
        if ($this->toldAt === null) {
            return $now;
        }
        try {
            $toldAt = CarbonImmutable::createFromFormat(DATE_ATOM, $this->toldAt)?->utc();
        } catch (InvalidFormatException) {
            $toldAt = null;
        }
        if (! $toldAt instanceof CarbonImmutable || $toldAt->greaterThan($now)) {
            throw new Rejection('invalid_told_at', 'Čas, kdy jsi to řekl, není platný.');
        }

        return $toldAt;
    }
}
