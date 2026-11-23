<?php

namespace App\Domain\Proposals\Commands\ReversePayment;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\RecordPayment\RecordPaymentCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Návrh „Stornovat platbu“ (#52 část C): storno je vždy na kartě (zakladatel 23. 11. 2026: „Storno je samostatná
 * akce, vždy potvrzená kartou“). Po souhlasu ho provede {@see ReversePayment} za řemeslníka, který souhlasil.
 * Klíč akce je z platby: táž platba se stornuje jednou, ať karet bylo kolik chce. Podpis zařízení se nežádá
 * (u plateb stačí potvrzení, zakladatel 23. 11. 2026).
 */
final readonly class ReversePaymentCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'reverse_payment';

    private const string CARD = 'Stornovat platbu %s od %s k dokladu %s ze dne %s? Doklad bude znovu k úhradě: zbude zaplatit %s.';

    public function __construct(private Actions $actions) {}

    public static function key(string $paymentId): string
    {
        return 'payment-reversal:'.strtolower($paymentId);
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'storno platby';
    }

    /** „Stornovat platbu 1 000 Kč od Jan Novák, 777 123 456 k dokladu 2026000015 ze dne 2026-11-23? Doklad bude znovu k úhradě: zbude zaplatit 2 375 Kč.“ */
    public function text(array $input): ?string
    {
        try {
            $payment = self::active($input);
            if ($payment === null) {
                return null;
            }
            $document = ReversePayment::document($payment->id);
            $rest = ExactAmount::sum([DocumentBilling::outstanding($document), (int) $payment->amount]);
        } catch (Rejection|ModelNotFoundException) {
            return null;
        }
        $issued = IssuedPayment::of($document);

        return sprintf(self::CARD, SpokenAmount::of((int) $payment->amount, $issued->currency), RecordPaymentCommand::customer($document), $issued->documentNumber, $payment->paid_on, SpokenAmount::of($rest, $issued->currency));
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
        $paymentId = $input['payment_id'];

        return $this->actions->run($actor, new ReversePayment($paymentId), self::key($paymentId));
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
