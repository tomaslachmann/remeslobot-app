<?php

namespace App\Domain\Proposals\Commands\IssueInvoice;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Snapshot\Parties;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\RoomCustomer;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Vstup karty „Vystavit a poslat“ (`issue_invoice`, #1160) z konceptu faktury: verze konceptu, platební podmínky,
 * kanál a náhled, jak ho řemeslník uvidí. Náhled je obsah konceptu se skutečnými platebními podmínkami
 * ({@see DocumentContent::previewOfDraft()}): částka k úhradě a otisk jsou tytéž, které porovná vystavení
 * (`IssueDocument`), takže karta neukáže jinou částku, než jaká se vystaví. Peníze nepočítá, jen převezme součty
 * z `DocumentTotals`. Skládá ho založení karty i ověření karty ({@see IssueInvoiceCommand::validate()}), jinde se
 * neskládá. Čte ve firmě z kontextu volajícího.
 *
 * Náhled nese, co karta v mobilu ukáže (#1507): komu, položky se sazbou a příznakem odhadu sazby, rozpis DPH, součty
 * a účet. Lhůta je ve dnech od vystavení: den splatnosti se určí až dnem vystavení a karta nevyprší.
 *
 * @phpstan-type PreviewLine array{name: string, quantity: string, unit: string, unit_price: int, vat_code: string|null, vat_rate_bp: int, vat_estimated: bool, total: int}
 * @phpstan-type Preview array{buyer: string|null, lines: list<PreviewLine>, recap: list<array<string, mixed>>, base: int, vat: int, total: int, cash_rounding: int, bank_account: array{number: string, iban: string}|null}
 * @phpstan-type CardInput array{document_id: string, expected_version: int, payable: int, preview_digest: string, payment_method: string, due_days: int, bank_account_id: string|null, channel: string|null, preview: Preview}
 */
final class InvoiceCardInput
{
    /** Pole vstupu karty v pořadí kontraktu. */
    public const array FIELDS = ['document_id', 'expected_version', 'payable', 'preview_digest', 'payment_method', 'due_days', 'bank_account_id', 'channel', 'preview'];

    /**
     * Vstup karty nad konceptem `$draft` v jeho aktuální verzi.
     *
     * @param  string|null  $bankAccountId  účet firmy; `null` = výchozí účet firmy
     * @param  string|null  $channel  kanál, kterým faktura po vystavení odejde; `null` = kanál zatím není
     * @return CardInput
     *
     * @throws Rejection `bank_account_required`, `invalid_due_term`, `document_lines_required`, odmítnutí položek
     *                   a výpočtu; `invalid_payload`, když účet `$bankAccountId` firma nemá
     */
    public static function of(Document $draft, PaymentMethod $method = PaymentMethod::Cashless, int $dueDays = PaymentTerms::DEFAULT_DUE_DAYS, ?string $bankAccountId = null, ?string $channel = null): array
    {
        try {
            $terms = PaymentTerms::resolve($method, $dueDays, $bankAccountId);
        } catch (ModelNotFoundException) {
            throw new Rejection('invalid_payload', 'Bankovní účet karty firma nemá.');
        }
        $content = DocumentContent::previewOfDraft($draft, Company::current()->today(), $terms);
        $estimated = array_map(fn (DraftLine $line) => $line->vatEstimated, DraftLines::of($draft));
        $totals = $content->totals->toArray();

        return [
            'document_id' => $draft->id,
            'expected_version' => $draft->version,
            'payable' => $content->totals->payable,
            'preview_digest' => $content->digest(),
            'payment_method' => $method->value,
            'due_days' => $dueDays,
            'bank_account_id' => $bankAccountId,
            'channel' => $channel,
            'preview' => [
                'buyer' => Parties::buyer($draft->job_id)['name'],
                'lines' => array_map(fn (array $line, array $computed, bool $vatEstimated) => [
                    'name' => $line['name'],
                    'quantity' => $line['quantity'],
                    'unit' => $line['unit'],
                    'unit_price' => $line['unit_price'],
                    'vat_code' => $line['vat_code'],
                    'vat_rate_bp' => $line['vat_rate_bp'],
                    'vat_estimated' => $vatEstimated,
                    'total' => $computed['total'],
                ], $content->lines, $totals['lines'], $estimated),
                'recap' => $totals['recap'],
                'base' => $totals['base'],
                'vat' => $totals['vat'],
                'total' => $totals['total'],
                'cash_rounding' => $totals['cash_rounding'],
                'bank_account' => $terms->bankAccount,
            ],
        ];
    }

    /**
     * Kanál, kterým by zpráva zákazníkovi zakázky konceptu odešla bez volby ({@see CustomerOutbox::offer()}); `null`,
     * když zákazník nemá místnost nebo kudy psát. TODO(#277): odeslání faktury tímhle kanálem po vystavení.
     */
    public static function defaultChannel(Document $draft): ?string
    {
        $room = RoomCustomer::roomIdOfPerson(JobCustomer::of($draft->job_id));

        return $room === null ? null : app(CustomerOutbox::class)->offer($room)->replyChannel;
    }
}
