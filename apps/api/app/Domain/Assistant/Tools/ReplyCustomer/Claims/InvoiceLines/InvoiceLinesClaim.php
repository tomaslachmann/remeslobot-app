<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\InvoiceLines;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\JobDetails\Documents\JobDocuments;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\GuidesRetry;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Invoice\InvoiceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\KnownToCustomer;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\SingleIdClaim;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Rooms\Outbound\TemplateAreas\InvoiceFacts\InInvoiceFactsArea;
use App\Domain\Units\Quantity\Quantity;
use App\Domain\Units\Unit;

/**
 * Tvrzení `invoice_lines` (#635): Bára zákazníkovi řekne položky jeho vystavené faktury. Zakladatel 17. 12. 2026
 * k tomu, že se položky k zákazníkovi nedostanou žádnou cestou: „Doplnit položky do tohoto PR (Doporučeno)“
 * („Kontrolované sdělení o faktuře umí říct i položky (název, množství, cena doplní kód).“). Model jen označí, že chce
 * položky, a dá id faktury; název, množství s jednotkou a cenu položky doplní kód z dokladu ({@see JobDocuments::lines()},
 * týž převod jako výstup nástrojů). Oporu dá právě to, co ji dá tvrzení `invoice` ({@see InvoiceClaim::support()}):
 * vystavená faktura zákazníka místnosti s vlastní úhradou; cizí doklad, dobropis ani koncept ne. Opora nese položky,
 * takže kontrola odpovědi zmínku o nich nezadrží.
 *
 * Patří do úzké oblasti faktur ({@see InInvoiceFactsArea}) se stejnou třídou rizika jako `invoice`: je to totéž sdělení
 * o faktuře (rozhodnutí výše). Známé je, když zákazník fakturu dostal ({@see InvoiceClaim::received()}): doklad je
 * neměnný, položky se platbami nemění. Dlouhý doklad zkrátí na {@see self::MAX_SPOKEN} položek a dovětek {@see self::MORE}.
 */
final readonly class InvoiceLinesClaim implements ConfirmUntilGranted, GuidesRetry, InInvoiceFactsArea, KnownToCustomer, SingleIdClaim
{
    public const string NAME = 'invoice_lines';

    /** Nejvíc položek ve zprávě; zbytek je na dokladu. */
    public const int MAX_SPOKEN = 8;

    public const string MORE = ', další položky najdete na faktuře';

    public function __construct(private InvoiceClaim $invoice) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function idKey(): string
    {
        return 'invoice_id';
    }

    public function schema(): array
    {
        return StrictSchema::object([
            'kind' => ['type' => 'string', 'enum' => [self::NAME]],
            $this->idKey() => ['type' => 'string', 'description' => 'id vystavené faktury tohoto zákazníka, když chce slyšet, co na ní je. Do textu dej {claim:n}: doplní se položky faktury s množstvím a cenou, třeba „pokládka dlažby (12 m², 7 200 Kč), doprava (1 paušál, 800 Kč)“. Položky, množství ani ceny kolem {claim:n} nepiš, třeba „Na faktuře je: {claim:1}.“'],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        $document = $this->document($claim, $script);
        if ($document === null) {
            return null;
        }

        $payment = IssuedPayment::of($document);

        return ['id' => $document->id, 'number' => $payment->documentNumber, 'lines' => JobDocuments::lines($document, $payment->currency)];
    }

    public function phrase(array $claim, ScriptContent $script): ?string
    {
        $document = $this->document($claim, $script);
        if ($document === null) {
            return null;
        }
        $lines = JobDocuments::lines($document, IssuedPayment::of($document)->currency);
        $spoken = array_map(
            fn (array $line): string => $line['name'].' ('.Quantity::fromDecimal($line['quantity'])->spoken().' '.Unit::from($line['unit'])->label().', '.$line['total'].')',
            array_slice($lines, 0, self::MAX_SPOKEN),
        );

        return implode(', ', $spoken).(count($lines) > self::MAX_SPOKEN ? self::MORE : '');
    }

    /** Zákazník fakturu dostal: položky dokladu se pak nemění. */
    public function known(array $claim, array $support): bool
    {
        return InvoiceClaim::received($support) !== null;
    }

    public function retryAdvice(array $claim, ScriptContent $script): string
    {
        return $this->invoice->retryAdvice($claim, $script);
    }

    public function riskType(): string
    {
        return self::class;
    }

    /** Bez opory nikdy nekončí: rada {@see retryAdvice()} má přednost. */
    public function endsTurnWithoutSupport(): bool
    {
        return false;
    }

    /**
     * Doklad, kterému dá oporu tvrzení `invoice`; jinak `null`.
     *
     * @param  array<string, mixed>  $claim
     */
    private function document(array $claim, ScriptContent $script): ?Document
    {
        $id = $this->invoice->support($claim, $script)['id'] ?? null;

        return is_string($id) ? Document::query()->whereKey($id)->first() : null;
    }
}
