<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\Payment;

use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\CustomerTopic;
use App\Domain\Company\Company;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Customer\CustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\People\Names\NameCase;
use App\Domain\Proposals\Types\Question\Contents\Handoff\Payment\PaymentChoices;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use Carbon\CarbonImmutable;

/**
 * Zákazník se ozval k úhradě nezaplacené faktury (#1522; zakladatel 22. 12. 2026: „Ano, jedna karta o platbě“):
 * zaplatil, zaplatí později, pošle část („Stejná karta; u sporu připomínka stojí“). Že jde o platbu, pozná Bára a řekne
 * to tématem; kód jeho slova nečte (ADR 0041). Řemeslník dostane jednu otázku s volbami „Zaplatil“, „Nezaplatil,
 * připomeň“ a „Zatím nepřipomínat“ ({@see PaymentChoices}) a připomínka platby na jeho odpověď počká.
 *
 * K otázce kód přidá fakturu, jen když má zákazník právě jednu nezaplacenou: pak „Zaplatil“ zapíše úhradu jejího
 * zbytku. S víc nezaplacenými nebo žádnou kód nehádá a volba „Zaplatil“ nic nezapíše.
 *
 * Vedle jiné odpovědi jde text Báry dál, jako u slevy: zákazníkovi tím nic neslibuje ani nepotvrzuje.
 */
final readonly class PaymentTopic implements CustomerTopic
{
    public function name(): string
    {
        return DecisionTopic::PAYMENT;
    }

    public function phrase(): array
    {
        return ['o platbě dám vědět %s', NameCase::Dative];
    }

    public function withholdsReply(): bool
    {
        return false;
    }

    public function questionSuffices(?int $requestedBp): bool
    {
        return false;
    }

    public function questionFields(?int $requestedBp, ?string $quoteId): array
    {
        return [];
    }

    public function customerFields(string $customerId): array
    {
        $now = CarbonImmutable::now();
        $issued = array_values(CustomerDocuments::of(Document::query()->where('state', Document::ISSUED), $customerId)->get()->all());
        $open = array_filter(DocumentBilling::balances($issued, Company::current()->timezone->localDate($now)), fn (array $balance): bool => $balance['state']->isOpen() && $balance['outstanding'] > 0);
        $invoice = count($open) === 1 ? array_find($issued, fn (Document $document): bool => isset($open[$document->id])) : null;
        $payment = $invoice === null ? null : IssuedPayment::of($invoice);

        return [PaymentChoices::FIELD => [
            'said_at' => $now->utc()->toAtomString(),
            ...($invoice === null || $payment === null ? [] : ['invoice' => [
                'document_id' => $invoice->id,
                'number' => $payment->documentNumber,
                'outstanding' => $open[$invoice->id]['outstanding'],
                'currency' => $payment->currency,
            ]]),
        ]];
    }
}
