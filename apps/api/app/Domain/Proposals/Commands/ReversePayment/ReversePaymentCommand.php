<?php

namespace App\Domain\Proposals\Commands\ReversePayment;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\RecordPayment\RecordPaymentCommand;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Proposals\Commands\ReversePayment\Returned\ReturnedInvoice;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Outbound\Returned\ReturnedMessages;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Návrh „Stornovat platbu“ (#52 část C): storno je vždy na kartě (zakladatel 23. 11. 2026: „Storno je samostatná
 * akce, vždy potvrzená kartou“). Po souhlasu ho provede {@see ReversePayment} za řemeslníka, který souhlasil.
 * Klíč akce je klíč schválení: dvě karty na tutéž platbu (každý uživatel firmy ve svém rozhovoru) jsou dvě akce
 * a druhou doména odmítne čitelně (`payment_already_reversed` pod zámkem platby; review #1438 B1). Karta zbytek
 * k úhradě neuvádí, do schválení by zastaral; řekne ho věta souhlasu z výsledku storna ({@see outcomeNote()},
 * rozhodnutí orchestrátora k review #1438 L4). Podpis zařízení se nežádá (u plateb stačí potvrzení, zakladatel
 * 23. 11. 2026).
 *
 * Když kvůli platbě zákazník nedostal připomínku nebo odpověď se zůstatkem, Bára se po stornu zeptá, jestli mu ji poslat
 * ({@see ReturnedMessages}, {@see ReturnedInvoice}). Pravidlo se bere z kontejneru až při použití: sahá na svátky, scoped
 * službu, a příkaz drží katalog nástrojů celý běh workeru (`TurnToolsGraphTest`).
 */
final readonly class ReversePaymentCommand implements ComposesText, LabelsKind, ReportsOutcome
{
    public const string NAME = 'reverse_payment';

    private const string CARD = 'Stornovat platbu %s zaplacenou %s (%sdoklad %s)? Doklad bude znovu k úhradě.';

    /** Zákazník před číslem dokladu v závorce karty ({@see RecordPaymentCommand::customer()}). */
    private const string CUSTOMER = '%s, ';

    private const string OUTCOME = 'Doklad %s je znovu k úhradě, zbývá zaplatit %s.';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'storno platby';
    }

    /**
     * „Stornovat platbu 1 000 Kč zaplacenou 23. 11. 2026 (Jan Novák, 777 123 456, doklad 2026000015)? Doklad bude znovu
     * k úhradě.“ U dokladu vymazaného zákazníka (#297) jen „(doklad 2026000015)“.
     */
    public function text(array $input): ?string
    {
        try {
            $payment = self::active($input);
            if ($payment === null) {
                return null;
            }
            $document = ReversePayment::document($payment->id);
        } catch (Rejection|ModelNotFoundException) {
            return null;
        }
        $issued = IssuedPayment::of($document);

        return sprintf(self::CARD, SpokenAmount::of((int) $payment->amount, $issued->currency), CarbonImmutable::parse($payment->paid_on)->format('j. n. Y'), RecordPaymentCommand::customer($document, self::CUSTOMER), $issued->documentNumber);
    }

    /** „Doklad 2026000015 je znovu k úhradě, zbývá zaplatit 2 375 Kč.“ z výsledku storna; za ní, že se Bára na zprávu, která kvůli platbě neodešla, už ptá ({@see ReturnedInvoice::NOTE}). */
    public function outcomeNote(Result $result): ?string
    {
        $documentId = $result->data['document_id'] ?? null;
        $outstanding = $result->data['outstanding'] ?? null;
        $document = is_string($documentId) && is_int($outstanding) ? Document::query()->find($documentId) : null;
        if (! $document instanceof Document) {
            return null;
        }
        $issued = IssuedPayment::of($document);

        return sprintf(self::OUTCOME, $issued->documentNumber, SpokenAmount::of($outstanding, $issued->currency)).app(ReturnedMessages::class)->note(ReturnedInvoice::NAME, $document->id);
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['payment_id'], [], 'invalid_payload');
        if (self::active($input) === null) {
            throw new Rejection('invalid_payload', 'Platba ve firmě není, nebo už je stornovaná.');
        }
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        /** @var array{payment_id: string} $input vstup ověřený ve {@see validate()} */
        $input = $command->input;

        $reversed = $this->actions->run($actor, new ReversePayment($input['payment_id']), $command->idempotencyKey);
        $documentId = $reversed->ok() ? $reversed->data['document_id'] ?? null : null;
        if (is_string($documentId)) {
            app(ReturnedMessages::class)->settle(ReturnedInvoice::NAME, $documentId, Actor::assistantFor($command->companyId, $command->approvedBy), $command->idempotencyKey, $command->proposalId);
        }

        return $reversed;
    }

    /**
     * Nestornovaná platba z `payment_id`, nebo `null`.
     *
     * @param  array<string, mixed>  $input
     * @return object{id: string, amount: int|string, paid_on: string}|null
     *
     * @throws Rejection neplatné `payment_id`
     */
    private static function active(array $input): ?object
    {
        $paymentId = PayloadFields::id($input, 'payment_id', 'invalid_payload');
        try {
            ReversePayment::document((string) $paymentId);
        } catch (ModelNotFoundException) {
            return null;
        }

        /** @var object{id: string, amount: int|string, paid_on: string}|null */
        return DB::table('payments')->where('id', $paymentId)->whereNull('reversed_at')->first(['id', 'amount', 'paid_on']);
    }
}
