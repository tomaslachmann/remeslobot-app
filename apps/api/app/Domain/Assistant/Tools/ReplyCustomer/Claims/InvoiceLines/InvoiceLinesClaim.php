<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\InvoiceLines;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\JobDetails\Documents\JobDocuments;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\AboutRecordedJob;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\GuidesRetry;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Invoice\InvoiceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\KnownToCustomer;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Rooms\Outbound\TemplateAreas\InvoiceFacts\InInvoiceFactsArea;
use App\Domain\Units\Quantity\Quantity;
use App\Domain\Units\Unit;
use Illuminate\Support\Arr;

/**
 * Tvrzení `invoice_lines` (#635): Bára zákazníkovi řekne položky jeho vystavené faktury. Zakladatel 17. 12. 2026
 * k tomu, že se položky k zákazníkovi nedostanou žádnou cestou: „Doplnit položky do tohoto PR (Doporučeno)“
 * („Kontrolované sdělení o faktuře umí říct i položky (název, množství, cena doplní kód).“). Model jen označí, že chce
 * položky, a dá id faktury; název, množství s jednotkou a cenu položky doplní kód z dokladu ({@see JobDocuments::lines()},
 * týž převod jako výstup nástrojů). Oporu dá právě to, co ji dá tvrzení `invoice` ({@see InvoiceClaim::support()}):
 * vystavená faktura zákazníka místnosti s vlastní úhradou; cizí doklad, dobropis ani koncept ne. Opora nese položky,
 * takže kontrola odpovědi zmínku o nich nezadrží; nese ale jen to, co fráze říká (název, množství, jednotka, cena celé
 * položky, zaokrouhlení), ne jednotkovou cenu: ta je u plátce s cenou bez DPH bez daně a kontrola by pustila volnou
 * větu „600 Kč za m²“, ze které si zákazník spočítá jinou částku (review #2099 S2).
 *
 * U hotovosti je částka faktury zaokrouhlená (tvrzení `invoice` říká částku k úhradě), takže za celým seznamem položek
 * zazní i zaokrouhlení ze snímku součtů, když není nulové: položky pak dají dohromady částku faktury (review #2099 S1).
 *
 * Patří do úzké oblasti faktur ({@see InInvoiceFactsArea}) se stejnou třídou rizika jako `invoice`: je to totéž sdělení
 * o faktuře (rozhodnutí výše). Známé je, když zákazník fakturu dostal ({@see InvoiceClaim::received()}): doklad je
 * neměnný, položky se platbami nemění. Dlouhý doklad zkrátí na {@see self::MAX_SPOKEN} položek a dovětek {@see self::MORE}.
 * Fráze je celá samostatná věta z kódu i s číslem dokladu („Na faktuře 2026000013 je: …“), stejně jako u `invoice`.
 */
final readonly class InvoiceLinesClaim implements AboutRecordedJob, ConfirmUntilGranted, GuidesRetry, InInvoiceFactsArea, KnownToCustomer
{
    public const string NAME = 'invoice_lines';

    /** Nejvíc položek ve zprávě; zbytek je na dokladu. */
    public const int MAX_SPOKEN = 8;

    public const string MORE = ', další položky najdete na faktuře';

    /** Před zaokrouhlením hotovosti ze snímku součtů, třeba „, zaokrouhlení -0,45 Kč“. */
    public const string ROUNDING = ', zaokrouhlení ';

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
            $this->idKey() => ['type' => 'string', 'description' => 'id vystavené faktury tohoto zákazníka, když chce slyšet, co na ní je. Za {claim:n} doplní kód celou větu i s číslem faktury a tečkou, třeba „Na faktuře 2026000013 je: pokládka dlažby (12 m², 7 200 Kč), doprava (1 paušál, 800 Kč).“ {claim:n} dej do textu jako samostatnou větu, ne doprostřed své. Položky, množství, ceny ani slova zbývá, doplatit či celkem kolem něj nepiš, jen pozdrav a případně další větu, třeba „Dobrý den. {claim:1}“'],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        $document = $this->document($claim, $script);
        if ($document === null) {
            return null;
        }

        $payment = IssuedPayment::of($document);
        $lines = JobDocuments::lines($document, $payment->currency);
        $rounding = self::rounding($document, $lines, $payment->currency);

        return [
            'id' => $document->id,
            'number' => $payment->documentNumber,
            'lines' => array_map(fn (array $line): array => Arr::except($line, ['unit_price']), $lines),
            ...($rounding === null ? [] : ['cash_rounding' => $rounding]),
        ];
    }

    public function phrase(array $claim, ScriptContent $script): ?string
    {
        $document = $this->document($claim, $script);
        if ($document === null) {
            return null;
        }
        $payment = IssuedPayment::of($document);
        $currency = $payment->currency;
        $lines = JobDocuments::lines($document, $currency);
        $rounding = self::rounding($document, $lines, $currency);
        $spoken = array_map(
            fn (array $line): string => $line['name'].' ('.Quantity::fromDecimal($line['quantity'])->withUnit(Unit::from($line['unit'])).', '.$line['total'].')',
            array_slice($lines, 0, self::MAX_SPOKEN),
        );

        return 'Na faktuře '.$payment->documentNumber.' je: '.implode(', ', $spoken)
            .(count($lines) > self::MAX_SPOKEN ? self::MORE : '')
            .($rounding === null ? '' : self::ROUNDING.$rounding).'.';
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

    public function jobIds(array $ids): array
    {
        return $this->invoice->jobIds($ids);
    }

    public function jobId(array $claim): ?string
    {
        return $this->invoice->jobId($claim);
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
     * Zaokrouhlení hotovosti ze snímku součtů ve tvaru k vyslovení, když není nulové a zazní všechny položky (jen pak
     * dají dohromady částku faktury); jinak `null`.
     *
     * @param  list<array<string, string>>  $lines
     */
    private static function rounding(Document $document, array $lines, string $currency): ?string
    {
        $rounding = $document->totals['cash_rounding'] ?? 0;

        return is_int($rounding) && $rounding !== 0 && count($lines) <= self::MAX_SPOKEN ? SpokenAmount::of($rounding, $currency) : null;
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
