<?php

namespace App\Domain\CustomerPortal\Page;

use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\PaymentQr\DocumentQr;
use App\Domain\Documents\PaymentQr\QrImage;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\Types\DocumentTypes;
use App\Support\Time\SpokenTime;
use LogicException;

/**
 * Vystavený doklad (faktura, dobropis) na stránce portálu (#278): titul a číslo jako v tisku, částka k úhradě,
 * splatnost, stav úhrady a QR platba. Všechno se bere z vystaveného dokladu a jeho čtení: platební údaje
 * a QR z {@see IssuedPayment} a {@see DocumentQr}, stav a zbytek z `DocumentBilling`; nic se nepočítá znovu.
 *
 * QR platba nese celou částku k úhradě dokladu, proto ji stránka ukáže jen u dokladu, který čeká na peníze a na
 * který ještě nic nepřišlo (zbytek je celá částka). Uhrazený nebo částečně zaplacený doklad ji nedostane, ať
 * zákazník nezaplatí podruhé nebo víc, než zbývá; zbytek řekne text stavu. Doklad bez QR platby (hotovost,
 * dobropis) ji nemá nikdy.
 *
 * PDF je ke stažení, až je vyrenderované (`pdfReady`); do té doby stránka řekne, že se připravuje. Texty jsou
 * v `lang/cs/portal.php` pod `portal.document.`; stav je klíč jejich textu.
 */
final readonly class PortalDocument
{
    /**
     * @param  string|null  $state  stav úhrady (`payable`, `overdue`, `paid`, nebo `settled` = celou částku pokryl dobropis
     *                              a žádná platba nepřišla, ať stránka neděkuje za peníze, které neodešly); `null` = doklad
     *                              vlastní úhradu nemá (dobropis)
     * @param  string|null  $outstanding  zbývá zaplatit, u dokladu, který na peníze čeká
     * @param  string|null  $qr  QR platba jako SVG; `null` = stránka ji neukáže
     * @param  string|null  $account  účet dodavatele k ruční platbě; `null` u dokladu bez platby na účet
     */
    public function __construct(
        public string $documentId,
        public string $title,
        public string $number,
        public string $amountLabel,
        public string $amount,
        public ?string $dueDate,
        public ?string $state,
        public ?string $outstanding,
        public ?string $qr,
        public ?string $account,
        public ?string $variableSymbol,
        public bool $pdfReady,
    ) {}

    /**
     * Volá se v kontextu firmy dokladu.
     *
     * @param  array{state: BillingState, outstanding: int}  $balance  stav a zbytek z `DocumentBilling::balances()`
     * @param  int  $allocated  přijaté platby dokladu z `DocumentBilling::allocated()` v haléřích
     *
     * @throws LogicException když doklad není vystavený nebo má poškozený snímek
     */
    public static function of(Document $document, array $balance, int $allocated, bool $pdfReady): self
    {
        $payment = IssuedPayment::of($document);
        $type = app(DocumentTypes::class)->get($document->doc_type);
        $vatPayer = $document->supplier_snapshot['vat_payer'] ?? null;
        $state = $balance['state'];
        $open = $state->isOpen();
        $toAccount = $payment->paysToSupplierAccount();
        $spayd = $open && $balance['outstanding'] === $payment->payable ? DocumentQr::of($document) : null;

        return new self(
            $document->id,
            $type->printedTitle(is_bool($vatPayer) ? $vatPayer : throw new LogicException('Snímek dodavatele nemá údaj o plátci DPH.')),
            $payment->documentNumber,
            $type->printedAmountLabel(),
            SpokenAmount::of($payment->payable, $payment->currency),
            $open ? SpokenTime::date($payment->dueDate) : null,
            self::state($state, $allocated),
            $open ? SpokenAmount::of($balance['outstanding'], $payment->currency) : null,
            $spayd === null ? null : QrImage::svg($spayd),
            $open && $toAccount ? $payment->account?->formatted() : null,
            $open && $toAccount ? $payment->variableSymbol : null,
            $pdfReady,
        );
    }

    /** Klíč textu stavu úhrady; uhrazená faktura bez jediné platby (celá dobropisovaná) je `settled`. */
    private static function state(BillingState $state, int $allocated): ?string
    {
        if ($state === BillingState::None) {
            return null;
        }

        return $state === BillingState::Paid && $allocated === 0 ? 'settled' : $state->value;
    }
}
