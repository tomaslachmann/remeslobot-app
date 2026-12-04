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
 * Vystavený doklad (faktura, dobropis) na stránce portálu (#278): přesně jako doklad, včetně QR platby, a vedle
 * toho samostatný řádek se stavem úhrady. Všechno se bere z vystaveného dokladu a jeho čtení: platební údaje
 * a QR z {@see IssuedPayment} a {@see DocumentQr}, stav, zbytek a přijaté platby z `DocumentBilling`; nic se
 * nepočítá znovu.
 *
 * Vystavený doklad je neměnný a platby se ho netýkají (rozhodnutí zakladatele 4. 12. 2026: „jedna faktura vystavena
 * je jeden dokument a na kolikrat ji zaplati se netyka faktury“, volba „Vždy, i po zaplacení“). Titul, číslo, částka,
 * splatnost, účet, variabilní symbol i QR platba se proto ukážou vždy stejně jako v PDF, ať je doklad zaplacený,
 * částečně zaplacený nebo dobropisovaný; QR nese celou částku k úhradě jako v PDF. Doklad, který QR platbu, účet
 * a variabilní symbol nemá ani v PDF (hotovost, dobropis), je nemá ani tady. Jak je na tom doklad s penězi,
 * říká jen řádek stavu úhrady.
 *
 * PDF je ke stažení, až je vyrenderované (`pdfReady`); do té doby stránka řekne, že se připravuje. Texty jsou
 * v `lang/cs/portal.php` pod `portal.document.`; stav je klíč jejich textu.
 */
final readonly class PortalDocument
{
    /**
     * @param  string  $dueDate  splatnost dokladu, jak je na dokladu
     * @param  string|null  $state  klíč textu stavu úhrady (`payable`, `overdue`, s částečnou platbou `payable_partly`
     *                              a `overdue_partly`, `paid`, nebo `settled` = celou částku pokryl dobropis a žádná
     *                              platba nepřišla, ať stránka neděkuje za peníze, které neodešly); `null` = doklad
     *                              vlastní úhradu nemá (dobropis)
     * @param  string|null  $outstanding  zbývá zaplatit, u dokladu, který na peníze čeká
     * @param  string|null  $paid  přijaté platby, u dokladu, na který už něco přišlo
     * @param  string|null  $qr  QR platba dokladu jako SVG; `null` = doklad ji nemá (hotovost, dobropis)
     * @param  string|null  $account  účet dodavatele z dokladu; `null` u dokladu bez platby na účet
     */
    public function __construct(
        public string $documentId,
        public string $title,
        public string $number,
        public string $amountLabel,
        public string $amount,
        public string $dueDate,
        public ?string $state,
        public ?string $outstanding,
        public ?string $paid,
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
        $spayd = DocumentQr::of($document);

        return new self(
            $document->id,
            $type->printedTitle(is_bool($vatPayer) ? $vatPayer : throw new LogicException('Snímek dodavatele nemá údaj o plátci DPH.')),
            $payment->documentNumber,
            $type->printedAmountLabel(),
            SpokenAmount::of($payment->payable, $payment->currency),
            SpokenTime::date($payment->dueDate),
            self::state($state, $allocated),
            $open ? SpokenAmount::of($balance['outstanding'], $payment->currency) : null,
            $allocated > 0 ? SpokenAmount::of($allocated, $payment->currency) : null,
            $spayd === null ? null : QrImage::svg($spayd),
            $toAccount ? $payment->account?->formatted() : null,
            $toAccount ? $payment->variableSymbol : null,
            $pdfReady,
        );
    }

    /**
     * Klíč textu stavu úhrady: otevřený doklad, na který už něco přišlo, řekne i zaplacenou částku (`_partly`);
     * uhrazená faktura bez jediné platby (celá dobropisovaná) je `settled`.
     */
    private static function state(BillingState $state, int $allocated): ?string
    {
        if ($state === BillingState::None) {
            return null;
        }
        if ($state->isOpen()) {
            return $allocated > 0 ? $state->value.'_partly' : $state->value;
        }

        return $state === BillingState::Paid && $allocated === 0 ? 'settled' : $state->value;
    }
}
