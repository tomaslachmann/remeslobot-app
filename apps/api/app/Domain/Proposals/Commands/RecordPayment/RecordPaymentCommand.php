<?php

namespace App\Domain\Proposals\Commands\RecordPayment;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\InvocationKeys;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Customer\ErasedCustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\People\Person;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\PayloadForModel;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Návrh „Zapsat platbu“ (#52 část B): řemeslník řekl, že dostal zaplaceno, a Bára bez povolení oblasti peníze
 * platbu jen navrhne. Po souhlasu ji zapíše {@see RecordManualPayment} za řemeslníka, který souhlasil. Vstup je
 * doklad, částka (`null` = celý zbytek), okamžik zprávy, ve které to řekl, a její ID. U karty o platbě (#1522) je
 * okamžik `null`: úhrada se zapíše dnem, kdy na kartu odpověděl (zakladatel 23. 12. 2026: „Den, kdy ťuknete“).
 *
 * Klíč akce není klíč návrhu, ale {@see self::key()} ze zprávy, dokladu a částky: dvě karty z téže zprávy (model
 * zavolal nástroj dvakrát, tah se obnovil) zapíšou platbu jednou. Táž částka z jiné zprávy je nová platba.
 * Podpis zařízení se nežádá (zakladatel 23. 11. 2026: „Ne, stačí potvrzení“).
 */
final readonly class RecordPaymentCommand implements ComposesText, LabelsKind, PayloadForModel
{
    public const string NAME = 'record_payment';

    private const string CARD = 'Zapsat platbu %s%s k dokladu %s? %s';

    /** Od koho platba je, za částkou na kartě i ve zprávě o zápisu ({@see self::customer()}). */
    private const string FROM = ' od %s';

    private const string REST = 'Zbude zaplatit %s.';

    private const string PAID = 'Doklad tím bude uhrazený.';

    public function __construct(private Actions $actions) {}

    /**
     * Klíč zápisu platby ze zprávy řemeslníka: totéž řečené jednou se zapíše jednou.
     *
     * @param  array{document_id: string, amount: int|null, message_id: string}  $input
     */
    public static function key(array $input): string
    {
        return InvocationKeys::fromMessage('payment', $input['message_id'], strtolower($input['document_id']), (string) ($input['amount'] ?? 'rest'));
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'zápis platby';
    }

    /**
     * „Zapsat platbu 1 000 Kč od Jan Novák, 777 123 456 k dokladu 2026000015? Zbude zaplatit 1 375 Kč.“ U dokladu
     * vymazaného zákazníka bez „od …“: „Zapsat platbu 1 000 Kč k dokladu 2026000015? Zbude zaplatit 1 375 Kč.“
     */
    public function text(array $input): ?string
    {
        try {
            [$document, $amount] = self::payable($input);
            $rest = ExactAmount::subtract(DocumentBilling::outstanding($document), $amount);
        } catch (Rejection|ModelNotFoundException) {
            return null;
        }
        $payment = IssuedPayment::of($document);

        return sprintf(self::CARD, SpokenAmount::of($amount, $payment->currency), self::customer($document), $payment->documentNumber, $rest === 0 ? self::PAID : sprintf(self::REST, SpokenAmount::of($rest, $payment->currency)));
    }

    /**
     * Zákazník dokladu, jak ho ukazují karty plateb (zápis i storno), dosazený do `$format` (běžně „ od …“). U dokladu vymazaného
     * zákazníka ({@see ErasedCustomerDocuments}, #297) nic: jeho jméno karta z dokladu neopisuje a „člověk bez jména“
     * by nic neřekl, doklad určuje číslo.
     */
    public static function customer(Document $document, string $format = self::FROM): string
    {
        return ErasedCustomerDocuments::includes($document) ? '' : sprintf($format, Person::query()->with('identifiers')->findOrFail(DocumentCustomer::of($document))->cardLabel());
    }

    /** Částka platby v korunách; `null` (celý zbytek) zůstane. */
    public function payloadForModel(array $payload): array
    {
        return SpokenAmount::fields($payload, ['amount']);
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['document_id', 'amount', 'told_at', 'message_id'], [], 'invalid_payload');
        if ($input['told_at'] !== null) {
            PayloadFields::text($input, 'told_at', 'invalid_payload');
        }
        PayloadFields::id($input, 'message_id', 'invalid_payload');
        try {
            self::payable($input);
        } catch (ModelNotFoundException) {
            throw new Rejection('invalid_payload', 'Doklad ve firmě není.');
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
        /** @var array{document_id: string, amount: int|null, told_at: string|null, message_id: string} $input */
        $input = $command->input;
        // Návrhy z kontejneru až tady: registr příkazů je jejich závislost, v konstruktoru by vznikl kruh.
        $toldAt = $input['told_at'] ?? app(Proposals::class)->answeredAt($command->proposalId)?->utc()->toAtomString();

        return $this->actions->run($actor, new RecordManualPayment($input['document_id'], $input['amount'], $toldAt), self::key($input));
    }

    /**
     * Doklad a částka, kterou na něj jde zapsat dnes ({@see RecordManualPayment::allocatable()}).
     *
     * @param  array<string, mixed>  $input
     * @return array{0: Document, 1: int}
     *
     * @throws Rejection|ModelNotFoundException
     */
    private static function payable(array $input): array
    {
        $documentId = (string) PayloadFields::id($input, 'document_id', 'invalid_payload');
        $amount = $input['amount'] ?? null;
        if ($amount !== null && ! is_int($amount)) {
            throw new Rejection('invalid_payload', 'Pole amount musí být celé číslo v haléřích, nebo null.');
        }
        $document = Document::query()->findOrFail($documentId);

        return [$document, RecordManualPayment::allocatable($document, $amount)];
    }
}
